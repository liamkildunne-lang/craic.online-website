// Loaded in <head>: hides the editable text for a moment so saved changes don't flash in over the
// original. cms.js shows it again as soon as the page's text has loaded (or after a second regardless).
document.documentElement.classList.add('cms-wait');
setTimeout(() => document.documentElement.classList.remove('cms-wait'), 1000);
