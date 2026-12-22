/*
 * Settings → Canary Warden: Disconnect asks before it acts.
 */
document.addEventListener('submit', function (event) {
    var form = event.target;

    if (
        form &&
        form.matches &&
        form.matches('form[data-cw-confirm]') &&
        !window.confirm(form.getAttribute('data-cw-confirm'))
    ) {
        event.preventDefault();
    }
});
