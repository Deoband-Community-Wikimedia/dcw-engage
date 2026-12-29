// Shows a section only while its dropdown has one of the listed answers.
(function () {
    function setHidden(section, hide) {
        section.hidden = hide;
        // Revealing re-enables every input, not just the ones disabled here.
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
