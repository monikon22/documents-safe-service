import $ from 'jquery';
import { apiRequest, errorMessages, formatBytes, formatDateTime } from './common.js';

const ALLOWED_EXTENSIONS = ['pdf', 'docx'];

/**
 * Upload page. The checks below are a UX convenience only: the server
 * validates the type, size and content of every file again.
 */
export function initUpload(root) {
    const maxBytes = Number(root.dataset.uploadMaxBytes);
    const $root = $(root);
    const byTestId = (id) => $root.find(`[data-testid="${id}"]`);

    const $form = byTestId('upload-form');
    const $input = byTestId('upload-input');
    const $submit = byTestId('upload-submit');
    const $progress = byTestId('upload-progress');
    const $bar = $progress.find('.progress-bar');
    const $success = byTestId('upload-success');
    const $error = byTestId('upload-error');
    const $dropzone = $root.find('[data-role="dropzone"]');
    const $selected = $root.find('[data-role="selected"]');
    const $spinner = $submit.find('.spinner-border');
    const $submitLabel = $submit.find('[data-role="submit-label"]');
    let busy = false;

    function setProgress(percent) {
        $progress.attr('aria-valuenow', percent);
        $bar.css('width', `${percent}%`).text(`${percent}%`);
    }

    function clearFeedback() {
        $success.addClass('d-none');
        $error.addClass('d-none');
        $progress.addClass('d-none');
        setProgress(0);
    }

    function setBusy(value) {
        busy = value;
        $input.prop('disabled', value);
        $submit.prop('disabled', value);
        $form.attr('aria-busy', String(value));
        $dropzone.toggleClass('is-disabled', value);
        $spinner.toggleClass('d-none', !value);
        $submitLabel.text(value ? 'Uploading...' : 'Upload');
    }

    function showSelected(file) {
        $selected.toggleClass('d-none', !file);
        $selected.text(file ? `${file.name} (${formatBytes(file.size)})` : '');
    }

    function showErrors(messages) {
        const $list = $error.find('[data-role="messages"]').empty();
        messages.forEach((message) => $list.append($('<li>').text(message)));
        $error.removeClass('d-none');
        $error[0].focus();
    }

    function showSuccess(document) {
        $success.find('[data-role="name"]').text(document.original_name);
        $success.find('[data-role="size"]').text(document.size_human);
        $success.find('[data-role="expires"]').text(formatDateTime(document.expires_at));
        $success.removeClass('d-none');
        $success[0].focus();
    }

    function precheck(file) {
        if (!file) {
            return 'Choose a file first.';
        }
        const extension = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : '';
        if (!ALLOWED_EXTENSIONS.includes(extension)) {
            return 'Only PDF and DOCX files are supported.';
        }
        if (file.size === 0) {
            return 'The file is empty.';
        }
        if (maxBytes > 0 && file.size > maxBytes) {
            return `The file is too large. The limit is ${formatBytes(maxBytes)}.`;
        }

        return null;
    }

    function send(file) {
        const data = new FormData();
        data.append('file', file);

        setBusy(true);
        setProgress(0);
        $progress.removeClass('d-none');

        apiRequest({
            url: '/api/documents',
            method: 'POST',
            data,
            processData: false,
            contentType: false,
            xhr() {
                const xhr = $.ajaxSettings.xhr();
                if (xhr.upload) {
                    xhr.upload.addEventListener('progress', (event) => {
                        if (event.lengthComputable && event.total > 0) {
                            setProgress(Math.round((event.loaded / event.total) * 100));
                        }
                    });
                }

                return xhr;
            },
        })
            .done((response) => {
                setProgress(100);
                $form[0].reset();
                showSelected(null);
                showSuccess(response.data);
            })
            .fail((jqXHR, textStatus) => {
                $progress.addClass('d-none');
                showErrors(errorMessages(jqXHR, textStatus));
            })
            .always(() => setBusy(false));
    }

    $form.on('submit', (event) => {
        event.preventDefault();
        if (busy) {
            return;
        }
        clearFeedback();
        const file = $input[0].files[0];
        const problem = precheck(file);
        if (problem) {
            showErrors([problem]);

            return;
        }
        send(file);
    });

    $input.on('change', () => {
        clearFeedback();
        showSelected($input[0].files[0] ?? null);
    });

    // Drag and drop: the dropped file is put into the input, the upload still starts on submit.
    $dropzone.on('dragenter dragover', (event) => {
        event.preventDefault();
        if (!busy) {
            $dropzone.addClass('is-dragover');
        }
    });
    $dropzone.on('dragleave dragend', () => $dropzone.removeClass('is-dragover'));
    $dropzone.on('drop', (event) => {
        event.preventDefault();
        $dropzone.removeClass('is-dragover');
        const files = event.originalEvent.dataTransfer?.files;
        if (busy || !files || files.length === 0) {
            return;
        }
        const transfer = new DataTransfer();
        transfer.items.add(files[0]);
        $input[0].files = transfer.files;
        $input.trigger('change');
    });

    // A file dropped next to the zone must not make the browser navigate to it.
    $(window).on('dragover drop', (event) => event.preventDefault());
}
