/*
 * Drives the page editor's "Copy to" button for tests/admin-editor-fields.php: once the
 * rich-text editors are up, clicks it and reports what the main language's title and body
 * hold and which panel is on screen.
 */
window.addEventListener('load', function () {
    var tries = 0;
    function field(name) {
        return document.querySelector('[name="' + name + '"]');
    }
    function report() {
        var body = field('en_GB#s_text');
        var editor = window.tinymce && body ? window.tinymce.get(body.id) : null;
        var source = window.tinymce ? window.tinymce.get(field('en_US#s_text').id) : null;
        if (!(editor && editor.initialized && source && source.initialized) && tries++ < 50) {
            setTimeout(report, 100);
            return;
        }
        var before = { title: field('en_GB#s_title').value, editor: !!editor };
        document.querySelector('[data-osc-copy]').click();
        var out = {
            before: before,
            title: field('en_GB#s_title').value,
            body: editor ? editor.getContent() : body.value,
            textarea: body.value,
            shown: Array.prototype.slice.call(document.querySelectorAll('.field-translate-panel'))
                .filter(function (panel) { return !panel.hidden; })
                .map(function (panel) { return panel.id; })
        };
        document.getElementById('osc-out').textContent = btoa(JSON.stringify(out));
    }
    report();
});
