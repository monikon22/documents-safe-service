import { Modal } from 'bootstrap';
import $ from 'jquery';
import { apiRequest, errorMessages, formatDateTime, formatRemaining } from './common.js';

const EXPIRY_RELOAD_COOLDOWN_MS = 5000;

/**
 * Document management page. All server data goes into the DOM through
 * textContent / .text() / setAttribute, never through HTML strings.
 */
export function initDocuments(root) {
    const $root = $(root);
    const byTestId = (id) => $root.find(`[data-testid="${id}"]`);
    const byRole = (role) => $root.find(`[data-role="${role}"]`);

    const states = {
        loading: byTestId('documents-loading'),
        empty: byTestId('documents-empty'),
        error: byTestId('documents-error'),
        table: byRole('table-wrap'),
    };
    const $errorMessage = byRole('error-message');
    const $rows = byRole('rows');
    const $heading = byRole('heading');
    const $alert = byTestId('documents-alert');
    const $paginationNav = byRole('pagination-nav');
    const $pagination = byTestId('documents-pagination');
    const rowTemplate = byRole('row-template')[0];

    const $modal = byTestId('delete-modal');
    const modal = new Modal($modal[0]);
    const $confirm = byTestId('delete-confirm');
    const $cancel = byTestId('delete-cancel');
    const $confirmSpinner = $confirm.find('.spinner-border');

    let currentPage = pageFromUrl();
    let requestSeq = 0;
    let request = null;
    let countdowns = []; // { cell, deadline } for the rows currently rendered
    let lastExpiryReload = 0;
    let pending = null; // { id, name, busy, focus }

    function pageFromUrl() {
        const page = Number.parseInt(new URLSearchParams(window.location.search).get('page') ?? '', 10);

        return Number.isInteger(page) && page > 0 ? page : 1;
    }

    function showState(name) {
        Object.entries(states).forEach(([key, $element]) => $element.toggleClass('d-none', key !== name));
        if (name !== 'table') {
            $paginationNav.addClass('d-none');
        }
    }

    function showAlert(state, text) {
        $alert
            .attr('data-state', state)
            .removeClass('d-none alert-success alert-danger')
            .addClass(state === 'success' ? 'alert-success' : 'alert-danger')
            .find('[data-role="alert-text"]')
            .text(text);
    }

    function findRow(id) {
        return $rows.children().filter((_, row) => row.dataset.documentId === id)[0] ?? null;
    }

    // Countdown

    function tick() {
        const now = Date.now();
        let expired = false;

        countdowns.forEach((item) => {
            const seconds = Math.ceil((item.deadline - now) / 1000);
            if (seconds <= 0) {
                item.cell.textContent = 'expired';
                item.cell.classList.add('text-danger');
                expired = true;
            } else {
                item.cell.textContent = formatRemaining(seconds);
            }
        });

        // The server hides expired documents, so one reload drops them from the table.
        // The cooldown prevents a reload loop if the client and server clocks disagree.
        if (expired && now - lastExpiryReload > EXPIRY_RELOAD_COOLDOWN_MS) {
            lastExpiryReload = now;
            load(currentPage, { silent: true });
        }
    }

    // Rendering

    function buildRow(doc) {
        const row = rowTemplate.content.firstElementChild.cloneNode(true);
        const cell = (id) => row.querySelector(`[data-testid="${id}"]`);

        row.dataset.documentId = doc.id;

        const name = cell('document-name');
        name.textContent = doc.original_name;
        name.title = doc.original_name;

        const badge = cell('document-type').querySelector('.badge');
        badge.textContent = String(doc.extension).toUpperCase();
        badge.classList.add(doc.extension === 'pdf' ? 'text-bg-danger' : 'text-bg-primary');

        cell('document-size').textContent = doc.size_human;

        const uploaded = cell('document-uploaded-at');
        uploaded.textContent = formatDateTime(doc.uploaded_at);
        uploaded.title = doc.uploaded_at;

        const expires = cell('document-expires-at');
        expires.textContent = formatDateTime(doc.expires_at);
        expires.title = doc.expires_at;

        // The deadline is derived from the server-computed remaining time so a wrong
        // client clock only skews the display, not the moment of expiry.
        countdowns.push({
            cell: cell('document-remaining'),
            deadline: Date.now() + Math.max(0, Number(doc.expires_in_seconds)) * 1000,
        });

        cell('document-delete').setAttribute('aria-label', `Delete ${doc.original_name}`);

        return row;
    }

    function paginationItem({ label, page, nav, disabled = false, active = false, testId = null }) {
        const item = document.createElement('li');
        item.className = 'page-item';
        item.classList.toggle('active', active);
        item.classList.toggle('disabled', disabled);

        const link = document.createElement(disabled ? 'span' : 'a');
        link.className = 'page-link';
        link.textContent = label;
        if (!disabled) {
            link.href = `?page=${page}`;
            if (nav) {
                link.dataset.nav = String(page);
                link.setAttribute('aria-label', label);
            } else {
                link.dataset.page = String(page);
            }
            if (testId) {
                link.dataset.testid = testId;
            }
            if (active) {
                link.setAttribute('aria-current', 'page');
            }
        }
        item.append(link);

        return item;
    }

    function renderPagination({ current_page: current, last_page: last }) {
        $pagination.empty();
        $paginationNav.toggleClass('d-none', last <= 1);
        if (last <= 1) {
            return;
        }

        const pages = new Set([1, last, current - 1, current, current + 1]);
        const visible = [...pages].filter((page) => page >= 1 && page <= last).sort((a, b) => a - b);
        const items = [paginationItem({ label: 'Previous', page: current - 1, nav: true, disabled: current <= 1, testId: 'page-prev' })];

        visible.forEach((page, index) => {
            if (index > 0 && page - visible[index - 1] > 1) {
                items.push(paginationItem({ label: '...', disabled: true }));
            }
            items.push(paginationItem({ label: String(page), page, active: page === current, testId: 'page-link' }));
        });
        items.push(paginationItem({ label: 'Next', page: current + 1, nav: true, disabled: current >= last, testId: 'page-next' }));

        $pagination.append(items);
    }

    function render(response, requestedPage, focus) {
        const { data, meta } = response;

        // The requested page no longer exists (e.g. its last row was deleted elsewhere).
        if (data.length === 0 && meta.total > 0 && requestedPage > meta.last_page) {
            load(meta.last_page, { focus });

            return;
        }

        currentPage = meta.current_page;
        window.history.replaceState(null, '', `?page=${currentPage}`);
        countdowns = [];
        $rows.empty();

        if (meta.total === 0) {
            showState('empty');

            return;
        }

        data.forEach((doc) => $rows.append(buildRow(doc)));
        showState('table');
        renderPagination(meta);
        tick();

        if (focus) {
            $heading[0].focus();
        }
    }

    function load(page, { silent = false, focus = false } = {}) {
        requestSeq += 1;
        const seq = requestSeq;
        request?.abort();

        if (!silent) {
            showState('loading');
        }

        request = apiRequest({ url: '/api/documents', method: 'GET', data: { page } })
            .done((response) => {
                if (seq === requestSeq) {
                    render(response, page, focus);
                }
            })
            .fail((jqXHR, textStatus) => {
                if (seq !== requestSeq || textStatus === 'abort') {
                    return;
                }
                countdowns = [];
                $errorMessage.text(`Could not load documents. ${errorMessages(jqXHR, textStatus).join(' ')}`);
                showState('error');
            });
    }

    // Deletion

    function setModalBusy(busy) {
        $confirm.prop('disabled', busy);
        $cancel.prop('disabled', busy);
        $confirmSpinner.toggleClass('d-none', !busy);
    }

    function removeRow(id) {
        findRow(id)?.remove();
        countdowns = countdowns.filter((item) => item.cell.isConnected);
        const empty = $rows.children().length === 0;
        // Refill the page and refresh the pagination; step back if this page is now empty.
        load(empty && currentPage > 1 ? currentPage - 1 : currentPage, { silent: !empty });
    }

    function finishDeletion(outcome, text) {
        const { id } = pending;
        pending.busy = false;

        if (outcome === 'error') {
            showAlert('error', text);
        } else {
            showAlert(outcome === 'deleted' ? 'success' : 'error', text);
            pending.focus = 'alert';
            removeRow(id);
        }
        modal.hide();
    }

    $rows.on('click', '[data-testid="document-delete"]', (event) => {
        const row = event.currentTarget.closest('tr');
        const name = row.querySelector('[data-testid="document-name"]').textContent;

        pending = { id: row.dataset.documentId, name, busy: false, focus: 'trigger' };
        byRole('delete-name').text(name);
        modal.show();
    });

    $confirm.on('click', () => {
        if (!pending || pending.busy) {
            return;
        }
        pending.busy = true;
        setModalBusy(true);
        const { id, name } = pending;

        apiRequest({ url: `/api/documents/${encodeURIComponent(id)}`, method: 'DELETE' })
            .done(() => finishDeletion('deleted', `"${name}" was deleted.`))
            .fail((jqXHR, textStatus) => {
                if (jqXHR.status === 404) {
                    finishDeletion('missing', `"${name}" was already deleted or has expired.`);
                } else {
                    finishDeletion('error', `Could not delete "${name}". ${errorMessages(jqXHR, textStatus).join(' ')}`);
                }
            });
    });

    // Do not let Escape or a backdrop click close the dialog mid-request.
    $modal.on('hide.bs.modal', (event) => {
        if (pending?.busy) {
            event.preventDefault();
        }
    });

    $modal.on('hidden.bs.modal', () => {
        setModalBusy(false);
        const current = pending;
        pending = null;
        if (!current) {
            return;
        }
        const trigger = current.focus === 'trigger' && findRow(current.id)?.querySelector('[data-testid="document-delete"]');
        (trigger || $alert.not('.d-none')[0] || $heading[0]).focus();
    });

    // Pagination and retry

    $pagination.on('click', 'a.page-link', (event) => {
        event.preventDefault();
        const link = event.currentTarget;
        const page = Number(link.dataset.page ?? link.dataset.nav);
        if (Number.isInteger(page) && page > 0) {
            load(page, { focus: true });
        }
    });

    byTestId('documents-retry').on('click', () => load(currentPage));

    window.setInterval(tick, 1000);
    load(currentPage);
}
