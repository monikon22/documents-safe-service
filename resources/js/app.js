import * as bootstrap from 'bootstrap';
import $ from 'jquery';
import { initUpload } from './upload.js';

window.bootstrap = bootstrap;
window.$ = window.jQuery = $;

// Each page marks its root element with data-page; the matching module wires it up.
const pages = {
    upload: initUpload,
};

const root = document.querySelector('[data-page]');
const init = root ? pages[root.dataset.page] : undefined;

if (init) {
    init(root);
}
