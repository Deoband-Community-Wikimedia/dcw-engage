// Conditional sections (#241): a section marked data-show-if-field / data-show-if-values is shown only
// while that dropdown question has one of the listed answers. Inputs inside a hidden section are
// disabled so a required question in it cannot block the browser's own submit check ("An invalid form
// control is not focusable"), and so nothing in it is posted. The server applies the same rule again
// (FormModel::stripHiddenAnswers / visibleFields), so this script only makes the page match it.
(function () {
    function setHidden(section, hide) {
        section.hidden = hide;
        // Revealing re-enables every input, not just the ones disabled here: after a reload Firefox restores
        // a previous "disabled" state onto fields this script never marked.
        section.querySelectorAll('input, select, textarea, button').forEach(function (el) {
            el.disabled = hide;
        });
    }

    var rules = [];
    document.querySelectorAll('.cond-section').forEach(function (section) {
        var form = section.closest('form');
        var field = section.getAttribute('data-show-if-field');
        var values;
        try { values = JSON.parse(section.getAttribute('data-show-if-values') || '[]'); } catch (e) { values = []; }
        if (!form || !field) return;

        var control = form.elements[field];
        if (!control || !control.addEventListener) return;
        rules.push({section: section, control: control, values: values});
    });

    // A controlling question may itself sit in a conditional section, so one change can ripple down a chain.
    // One pass per rule is enough for the longest possible chain.
    function update() {
        rules.forEach(function () {
            rules.forEach(function (rule) {
                var parent = rule.control.closest('.cond-section');
                var shown = !(parent && parent.hidden) && rule.values.indexOf((rule.control.value || '').trim()) !== -1;
                setHidden(rule.section, !shown);
            });
        });
    }
    rules.forEach(function (rule) {
        rule.control.addEventListener('change', update);
        rule.control.addEventListener('input', update);
    });
    update();
})();
