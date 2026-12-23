const sectionsContainer = document.getElementById('sections_container');
const builderForm = document.getElementById('builderForm');
let fieldCounter = 0;

// Question types whose answers the organiser lists. A rating's 1 to 5 scale is fixed.
const OPTION_TYPES = ['select', 'radio', 'checkbox_group'];
const LENGTH_TYPES = ['text', 'textarea'];

// Every field key that was ever loaded from a saved schema in this session.
// Never shrinks, so a trashed question's key can't be handed to a new question
// (which would silently attach the old question's answers to it).
const savedFieldNames = new Set();

function createFieldCard(fieldData = null, targetContainer = null) {
    fieldCounter++;
    const card = document.createElement('div');
    card.className = 'field-card';
    card.id = `field_${fieldCounter}`;

    // The saved key is fixed for the life of the field; the label is display-only.
    // Editing the label must never change the key answers are stored under.
    if (fieldData && fieldData.name) {
        card.dataset.fieldName = fieldData.name;
        savedFieldNames.add(fieldData.name);
    }

    const label = fieldData ? fieldData.label : '';
    const type = fieldData ? fieldData.type : 'text';
    const requiredStr = fieldData && fieldData.required ? 'checked' : '';
    const optionsStr = fieldData && fieldData.options ? fieldData.options.join(', ') : '';

    const alertsStr = fieldData && fieldData.alerts
        ? Object.entries(fieldData.alerts).map(([answer, emails]) => emails ? `${answer} = ${emails}` : answer).join('\n')
        : '';

    card.innerHTML = `
        <div class="row">
            <div class="field-main">
                <div class="label-toolbar">
                    <button type="button" class="btn-outline btn-sm label-fmt-btn fmt-bold" data-wrap="'''" title="Bold">B</button>
                    <button type="button" class="btn-outline btn-sm label-fmt-btn fmt-italic" data-wrap="''" title="Italic">I</button>
                    <button type="button" class="btn-outline btn-sm label-fmt-link" title="Link">Link</button>
                </div>
                <input type="text" class="field-title-input field-label" placeholder="Question title (e.g. Full name)" value="${label.replace(/"/g, '&quot;')}" required>
            </div>
            <div class="field-side">
                <select class="field-type" data-field-id="${fieldCounter}">
                    <option value="text" ${type === 'text' ? 'selected' : ''}>Short Answer</option>
                    <option value="textarea" ${type === 'textarea' ? 'selected' : ''}>Paragraph</option>
                    <option value="email" ${type === 'email' ? 'selected' : ''}>Email Address</option>
                    <option value="select" ${type === 'select' ? 'selected' : ''}>Dropdown Menu</option>
                    <option value="radio" ${type === 'radio' ? 'selected' : ''}>Radio Buttons (one choice)</option>
                    <option value="rating" ${type === 'rating' ? 'selected' : ''}>Rating Scale (1 to 5)</option>
                    <option value="checkbox" ${type === 'checkbox' ? 'selected' : ''}>Checkbox</option>
                    <option value="checkbox_group" ${type === 'checkbox_group' ? 'selected' : ''}>Multiple Choice (Checkboxes)</option>
                    <option value="file" ${type === 'file' ? 'selected' : ''}>File Upload</option>
                    <option value="url" ${type === 'url' ? 'selected' : ''}>Link (web address)</option>
                </select>
            </div>
        </div>

        <div class="options-wrapper" id="options_wrapper_${fieldCounter}">
            <label>Options (comma separated)</label>
            <input type="text" class="field-options" placeholder="Option 1, Option 2, Option 3" value="${optionsStr.replace(/"/g, '&quot;')}">
            <label for="alerts_${fieldCounter}">Alert emails by answer (optional)</label>
            <textarea class="field-alerts" id="alerts_${fieldCounter}" rows="2" placeholder="One answer per line: answer = name@example.org, other@example.org">${alertsStr.replace(/&/g, '&amp;').replace(/</g, '&lt;')}</textarea>
        </div>

        <div class="length-wrapper" id="length_wrapper_${fieldCounter}">
            <label for="min_length_${fieldCounter}">Minimum characters (optional)</label>
            <input type="number" class="field-min-length" id="min_length_${fieldCounter}" min="1" step="1" value="${Number(fieldData && fieldData.min_length) || ''}">
            <label for="max_length_${fieldCounter}">Maximum characters (optional)</label>
            <input type="number" class="field-max-length" id="max_length_${fieldCounter}" min="1" step="1" value="${Number(fieldData && fieldData.max_length) || ''}">
        </div>

        <div class="toggle-wrapper either-wrapper" id="either_wrapper_${fieldCounter}">
            <input type="checkbox" class="field-or-next" id="either_${fieldCounter}" ${fieldData && fieldData.or_next ? 'checked' : ''}>
            <label for="either_${fieldCounter}">Accept a link instead (add a Link question right below; one of the two is required)</label>
        </div>

        <div class="row field-foot">
            <div class="toggle-wrapper">
                <input type="checkbox" class="field-required" id="req_${fieldCounter}" ${requiredStr}>
                <label for="req_${fieldCounter}">Required Question</label>
            </div>
            <div class="field-actions">
                <button type="button" class="btn-outline btn-sm" title="Move up" data-field-action="up" data-field-id="${fieldCounter}">&uarr;</button>
                <button type="button" class="btn-outline btn-sm" title="Move down" data-field-action="down" data-field-id="${fieldCounter}">&darr;</button>
                <button type="button" class="btn-danger" data-field-action="remove" data-field-id="${fieldCounter}">Trash</button>
            </div>
        </div>
    `;
    // Set from script: the policy allows that, unlike a style attribute in the markup above.
    card.querySelector('.options-wrapper').style.display = OPTION_TYPES.includes(type) ? 'block' : 'none';
    card.querySelector('.either-wrapper').style.display = type === 'file' ? '' : 'none';
    card.querySelector('.length-wrapper').style.display = LENGTH_TYPES.includes(type) ? '' : 'none';

    (targetContainer || document.querySelector('.section-fields')).appendChild(card);
}

// Toggle options visibility if select is chosen
window.toggleOptions = function (selectElement, id) {
    const wrapper = document.getElementById(`options_wrapper_${id}`);
    wrapper.style.display = OPTION_TYPES.includes(selectElement.value) ? 'block' : 'none';
    document.getElementById(`either_wrapper_${id}`).style.display = selectElement.value === 'file' ? '' : 'none';
    document.getElementById(`length_wrapper_${id}`).style.display = LENGTH_TYPES.includes(selectElement.value) ? '' : 'none';
};

// Remove a field block
window.removeField = function (id) {
    document.getElementById(`field_${id}`).remove();
};

// Move a field card within its own section. Field order is read from the DOM.
window.moveField = function (id, direction) {
    const card = document.getElementById(`field_${id}`);
    if (!card) return;
    const fieldsContainer = card.parentElement;

    if (direction === -1) {
        const prev = card.previousElementSibling;
        if (prev) fieldsContainer.insertBefore(card, prev);
    } else {
        const next = card.nextElementSibling;
        if (next) fieldsContainer.insertBefore(next, card);
    }
};

// --- Question label and section title formatting toolbar (wikitext syntax, see #61) ---
// Same Bold/Italic/Link syntax as the description toolbar below, but
// deliberately without heading/indent/list — those are block-level
// constructs that don't make sense inside a single-line question label.
// Delegated on the sections container so dynamic field cards share one listener.
sectionsContainer.addEventListener('click', function(e) {
    const wrapBtn = e.target.closest('.label-fmt-btn');
    const linkBtn = e.target.closest('.label-fmt-link');
    if (!wrapBtn && !linkBtn) return;

    // The input is the element right after the toolbar: a question's label, or a section's title.
    const input = e.target.closest('.label-toolbar').nextElementSibling;
    const start = input.selectionStart;
    const end = input.selectionEnd;
    const value = input.value;
    const selected = value.slice(start, end);

    let replacement, cursorOffset, selectLength;
    if (wrapBtn) {
        const marker = wrapBtn.dataset.wrap;
        replacement = marker + selected + marker;
        cursorOffset = marker.length;
        selectLength = selected.length;
    } else {
        const url = window.prompt('Link URL (http:// or https://):', 'https://');
        if (!url) return;
        const text = selected || 'link text';
        replacement = '[' + url + ' ' + text + ']';
        cursorOffset = replacement.length;
        selectLength = 0;
    }

    input.value = value.slice(0, start) + replacement + value.slice(end);
    input.focus();
    input.setSelectionRange(start + cursorOffset, start + cursorOffset + selectLength);
});
// --- Wikitext formatting toolbar (wikitext syntax, see #44) ---
// Wires one toolbar's buttons to one <textarea>. It's a plain <textarea>, not
// contenteditable, so there's no execCommand to lean on: everything works on the
// textarea's selection. Used for the form description and for every section
// introduction, so there is a single copy of this logic. A function declaration
// (not a const) so createSection(), which runs earlier, can call it.
function wireWikiToolbar(toolbar, textarea) {
    const getLineBounds = function (value, pos) {
        const start = value.lastIndexOf('\n', pos - 1) + 1;
        let end = value.indexOf('\n', pos);
        if (end === -1) end = value.length;
        return { start: start, end: end };
    };

    // Replaces [start, end) with `replacement`, then places the cursor
    // (or a selection, if selectLength is given) at start + selectOffset.
    const replaceRange = function (start, end, replacement, selectOffset, selectLength) {
        const value = textarea.value;
        textarea.value = value.slice(0, start) + replacement + value.slice(end);
        const cursor = start + selectOffset;
        textarea.focus();
        textarea.setSelectionRange(cursor, cursor + (selectLength || 0));
    };

    const wrapSelection = function (marker) {
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const selected = textarea.value.slice(start, end);
        replaceRange(start, end, marker + selected + marker, marker.length, selected.length);
    };

    // Re-clicking a heading button on an already-headinged line swaps the
    // level instead of nesting a second pair of markers onto it.
    const toggleHeadingLine = function (marker) {
        const pos = textarea.selectionStart;
        const bounds = getLineBounds(textarea.value, pos);
        const line = textarea.value.slice(bounds.start, bounds.end);
        const bare = line.replace(/^={2,3}\s+/, '').replace(/\s+={2,3}$/, '');
        const replacement = marker + ' ' + bare + ' ' + marker;
        replaceRange(bounds.start, bounds.end, replacement, marker.length + 1, bare.length);
    };

    const increaseIndent = function () {
        const pos = textarea.selectionStart;
        const bounds = getLineBounds(textarea.value, pos);
        const line = textarea.value.slice(bounds.start, bounds.end);
        const existing = line.match(/^(:+)/);
        const level = Math.min((existing ? existing[1].length : 0) + 1, 3); // cap: #44 asks for up to level 3
        const rest = line.replace(/^:+\s*/, '');
        const replacement = ':'.repeat(level) + ' ' + rest;
        replaceRange(bounds.start, bounds.end, replacement, replacement.length, 0);
    };

    const insertLink = function () {
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const url = window.prompt('Link URL (http:// or https://):', 'https://');
        if (!url) return;
        const text = textarea.value.slice(start, end) || 'link text';
        const replacement = '[' + url + ' ' + text + ']';
        replaceRange(start, end, replacement, replacement.length, 0);
    };

    // Prefixes the current line with the list marker, e.g. '* ' or '# '
    // (see #47). Re-clicking the same marker removes it (toggle off);
    // clicking the other marker swaps it, same "one marker per line" rule
    // MiniWikiText::render() applies when grouping lines into a list.
    const toggleListLine = function (marker) {
        const pos = textarea.selectionStart;
        const bounds = getLineBounds(textarea.value, pos);
        const line = textarea.value.slice(bounds.start, bounds.end);
        const existing = line.match(/^([*#])\s*/);
        const rest = line.replace(/^[*#]\s*/, '');
        const replacement = (existing && existing[1] === marker) ? rest : marker + ' ' + rest;
        replaceRange(bounds.start, bounds.end, replacement, replacement.length, 0);
    };

    toolbar.addEventListener('click', function (e) {
        const btn = e.target.closest('button');
        if (!btn) return;

        if (btn.dataset.wikiWrap) {
            wrapSelection(btn.dataset.wikiWrap);
        } else if (btn.dataset.wikiHeading) {
            toggleHeadingLine(btn.dataset.wikiHeading);
        } else if (btn.dataset.wikiIndent) {
            increaseIndent();
        } else if (btn.dataset.wikiLink) {
            insertLink();
        } else if (btn.dataset.wikiList) {
            toggleListLine(btn.dataset.wikiList);
        }
    });
}

// After-submission message box: same toolbar as the description, built from its buttons.
// Hidden for feedback forms, which have no application receipt to customise.
(function () {
    const src = document.getElementById('description_toolbar');
    const bar = document.getElementById('success_message_toolbar');
    const box = document.getElementById('success_message');
    if (src && bar && box) {
        Array.from(src.children).forEach(function (btn) { bar.appendChild(btn.cloneNode(true)); });
        wireWikiToolbar(bar, box);
    }
    const kindSel = document.getElementById('form_kind');
    const wrap = document.getElementById('success_message_wrap');
    if (kindSel && wrap) {
        const sync = function () { wrap.style.display = kindSel.value === 'feedback' ? 'none' : ''; };
        kindSel.addEventListener('change', sync);
        sync();
    }
})();

const descriptionToolbar = document.getElementById('description_toolbar');
if (descriptionToolbar) {
    const descriptionTextarea = document.getElementById('form_description');
    wireWikiToolbar(descriptionToolbar, descriptionTextarea);

    // Auto-grow the textarea to fit its content instead of a fixed height
    // with an inner scrollbar (see #47).
    const autoGrowDescription = function () {
        descriptionTextarea.style.height = 'auto';
        descriptionTextarea.style.height = descriptionTextarea.scrollHeight + 'px';
    };
    descriptionTextarea.addEventListener('input', autoGrowDescription);
    window.addEventListener('load', autoGrowDescription);
}

let sectionCounter = 0;
let slugEdited = false;


function createSection(sectionData = {}) {
    sectionCounter++;

    const section = document.createElement('section');
    section.className = 'form-section-card';
    section.dataset.sectionId = sectionData.id || ('section_' + sectionCounter);
    // A saved "show only when" rule names a question by its saved key; it is matched to that question's card in refreshConditions().
    section._cond = {cardId: '', values: [], pending: sectionData.show_if || null};

    section.innerHTML = `
        <div class="section-metadata">
            <div class="row section-card-header">
                <strong>Section ${sectionCounter}</strong>
                <button type="button" class="btn-danger remove-section-btn">Remove section</button>
            </div>

            <label for="section_title_${sectionCounter}">Section title</label>
            <div class="label-toolbar">
                <button type="button" class="btn-outline btn-sm label-fmt-btn fmt-bold" data-wrap="'''" title="Bold">B</button>
                <button type="button" class="btn-outline btn-sm label-fmt-btn fmt-italic" data-wrap="''" title="Italic">I</button>
                <button type="button" class="btn-outline btn-sm label-fmt-link" title="Link">Link</button>
            </div>

            <input type="text" id="section_title_${sectionCounter}" class="section-title" placeholder="e.g. Personal details" value="${String(sectionData.title || '').replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;')}">

            <label for="section_description_${sectionCounter}">Section introduction (optional)</label>
            <textarea id="section_description_${sectionCounter}" class="section-description" rows="2" placeholder="Briefly explain this section to applicants">${String(sectionData.description || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')}</textarea>

            <div class="section-condition">
                <label>Show this section only when (optional)</label>
                <select class="cond-field"><option value="">Always show this section</option></select>
                <div class="cond-values"></div>
                <span class="hint cond-hint">Pick a dropdown question from another section, then tick the answers that should reveal this section. Applicants who choose anything else never see it, and its questions are not required.</span>
            </div>
        </div>

        <div class="section-fields"></div>
        <button type="button" class="btn-outline btn-sm add-section-field">+ Add question to section</button>
    `;

    sectionsContainer.appendChild(section);

    const introToolbarSource = document.getElementById('description_toolbar');
    if (introToolbarSource) {
        const introTextarea = section.querySelector('.section-description');
        const introToolbar = introToolbarSource.cloneNode(true);
        introToolbar.removeAttribute('id');
        introToolbar.classList.add('section-intro-toolbar');
        introTextarea.parentNode.insertBefore(introToolbar, introTextarea);
        wireWikiToolbar(introToolbar, introTextarea);
    }

    const fieldContainer = section.querySelector('.section-fields');

    if (Array.isArray(sectionData.fields) && sectionData.fields.length) {
        sectionData.fields.forEach(field => createFieldCard(field, fieldContainer));
    }

    return section;
}


sectionsContainer.addEventListener('click', function (e) {
    const add = e.target.closest('.add-section-field');
    if (add) {
        createFieldCard(null, add.closest('.form-section-card').querySelector('.section-fields'));
        return;
    }
    const remove = e.target.closest('.remove-section-btn');
    if (remove) {
        const section = remove.closest('.form-section-card');
        const all = sectionsContainer.querySelectorAll('.form-section-card');
        if (all.length <= 1) {
            window.alert('A form must have at least one section.');
            return;
        }
        if (section.querySelectorAll('.field-card').length > 0
            && !window.confirm('This section contains questions. Removing it will permanently remove those questions from this form. Continue?')) {
            return;
        }
        section.remove();
    }
});

if (typeof existingSchema !== 'undefined' && existingSchema) {
    document.getElementById('form_title').value = existingSchema.title || '';
    document.getElementById('form_description').value = existingSchema.description || '';
    document.getElementById('banner_image').value = existingSchema.banner_image || '';
    document.getElementById('form_type').value = typeof existingFormType !== 'undefined' ? existingFormType : '';
    slugEdited = true;

    if (Array.isArray(existingSchema.sections) && existingSchema.sections.length) {
        existingSchema.sections.forEach(sectionData => createSection(sectionData));
    } else {
        const section = createSection({title: '', description: ''});
        const container = section.querySelector('.section-fields');
        if (Array.isArray(existingSchema.fields) && existingSchema.fields.length) {
            existingSchema.fields.forEach(field => createFieldCard(field, container));
        } else {
            createFieldCard(null, container);
        }
    }
} else {
    const section = createSection({title: '', description: ''});
    createFieldCard(null, section.querySelector('.section-fields'));
}

const addSectionBtn = document.getElementById('add_section_btn');
const addQuestionBtn = document.getElementById('add_question_btn');
const useSectionsToggle = document.getElementById('use_sections');

// Existing forms with saved sections default to ON.
// New forms and legacy flat forms default to OFF.
const hasSavedSections = typeof existingSchema !== 'undefined'
    && existingSchema
    && Array.isArray(existingSchema.sections)
    && existingSchema.sections.length > 0;

function syncSectionMode() {
    const useSections = useSectionsToggle.checked;

    sectionsContainer.classList.toggle('sections-disabled', !useSections);

    addSectionBtn.style.display = useSections ? '' : 'none';
    addQuestionBtn.classList.toggle('u-display-none', useSections);
}

useSectionsToggle.checked = Boolean(hasSavedSections);
useSectionsToggle.addEventListener('change', syncSectionMode);

// Add a question to the end of the flat question list.
addQuestionBtn.addEventListener('click', () => {
    const sections = sectionsContainer.querySelectorAll('.form-section-card');
    const lastSection = sections[sections.length - 1];

    if (!lastSection) return;

    createFieldCard(null, lastSection.querySelector('.section-fields'));
});

// Add a new section.
addSectionBtn.addEventListener('click', () => {
    const section = createSection({title: '', description: ''});
    section.querySelector('.section-title').focus();
});

syncSectionMode();

// Auto-generate URL Slug from Title
const formTypeInput = document.getElementById('form_type');
if (formTypeInput) {
    formTypeInput.addEventListener('input', function () {
        slugEdited = true;
    });
}

const formTitleInput = document.getElementById('form_title');
if (formTitleInput) {
    formTitleInput.addEventListener('input', function (e) {
        if (!slugEdited) {
            const title = e.target.value;
            const slug = title.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/(^-|-$)/g, '');
            if (formTypeInput) formTypeInput.value = slug;
        }
    });
}

// --- Conditional sections (#241) ---
// Each section can be limited to applicants who gave certain answers to a dropdown question that
// lives in another, always-shown section. State is kept on the section element (section._cond);
// buildSchemaFromForm() turns it into schema section.show_if.
function plainLabel(text) {
    return String(text || '').replace(/'{2,}/g, '').replace(/\[(https?:\/\/\S+)\s+([^\]]*)\]/g, '$2').trim();
}

function dropdownOptions(card) {
    return card.querySelector('.field-options').value.split(',').map(o => o.trim()).filter(o => o.length > 0);
}

// Does "from" depend on "target", directly or through other sections?
function sectionDependsOn(from, target) {
    const seen = new Set();
    let section = from;
    while (section && !seen.has(section)) {
        seen.add(section);
        const card = section._cond && section._cond.cardId ? document.getElementById(section._cond.cardId) : null;
        section = card ? card.closest('.form-section-card') : null;
        if (section === target) return true;
    }
    return false;
}

function refreshConditions() {
    const sections = Array.from(document.querySelectorAll('.form-section-card'));
    const kindSelect = document.getElementById('form_kind');
    const feedback = kindSelect && kindSelect.value === 'feedback';

    // A saved rule names its question by key: find that question's card now that every card exists.
    sections.forEach(section => {
        const cond = section._cond;
        if (cond && cond.pending) {
            const card = Array.from(document.querySelectorAll('.field-card'))
                .find(c => c.dataset.fieldName === cond.pending.field);
            if (card) {
                cond.cardId = card.id;
                cond.values = (cond.pending.values || []).slice();
            }
            cond.pending = null;
        }
    });

    sections.forEach(section => {
        const cond = section._cond;
        const box = section.querySelector('.section-condition');
        const select = section.querySelector('.cond-field');
        const valuesBox = section.querySelector('.cond-values');
        if (!cond || !box) return;
        box.style.display = feedback ? 'none' : '';

        // Dropdown questions in OTHER sections, except ones that already depend on this section (a loop).
        const candidates = [];
        sections.forEach(other => {
            if (other === section || sectionDependsOn(other, section)) return;
            other.querySelectorAll('.field-card').forEach(card => {
                if (card.querySelector('.field-type').value === 'select') candidates.push(card);
            });
        });

        // A rule is never dropped silently: if its question was deleted, changed type or moved into a
        // conditional section, the rule stays and the box below warns until the organiser fixes it.
        const gone = cond.cardId && !candidates.some(c => c.id === cond.cardId);

        select.innerHTML = '';
        if (gone) {
            const lost = document.createElement('option');
            lost.value = cond.cardId;
            lost.textContent = '(question no longer available)';
            select.appendChild(lost);
        }
        const always = document.createElement('option');
        always.value = '';
        always.textContent = 'Always show this section';
        select.appendChild(always);
        candidates.forEach(card => {
            const o = document.createElement('option');
            o.value = card.id;
            o.textContent = plainLabel(card.querySelector('.field-label').value) || '(untitled question)';
            select.appendChild(o);
        });
        select.value = cond.cardId;

        valuesBox.innerHTML = '';
        const warn = text => {
            const w = document.createElement('div');
            w.className = 'cond-warning';
            w.setAttribute('role', 'alert');
            w.textContent = text;
            valuesBox.appendChild(w);
        };
        const controller = cond.cardId ? document.getElementById(cond.cardId) : null;
        if (gone || (cond.cardId && !controller)) {
            warn('The question this section depends on was removed, is no longer a dropdown, or now depends on this section. Pick a question, or choose "Always show this section".');
        } else if (controller) {
            const options = dropdownOptions(controller);
            const stale = cond.values.filter(v => !options.includes(v));
            const lead = document.createElement('div');
            lead.className = 'cond-lead';
            lead.textContent = 'is one of:';
            valuesBox.appendChild(lead);
            options.concat(stale).forEach(opt => {
                const isStale = !options.includes(opt);
                const label = document.createElement('label');
                label.className = 'cond-option' + (isStale ? ' cond-stale' : '');
                const box2 = document.createElement('input');
                box2.type = 'checkbox';
                box2.checked = cond.values.includes(opt);
                box2.addEventListener('change', () => {
                    cond.values = box2.checked
                        ? cond.values.concat([opt])
                        : cond.values.filter(v => v !== opt);
                    refreshConditions();
                });
                label.appendChild(box2);
                label.appendChild(document.createTextNode(' ' + opt + (isStale ? ' (no longer an option)' : '')));
                valuesBox.appendChild(label);
            });
            if (stale.length) warn('An answer chosen here is no longer one of the dropdown\'s options. Untick it, or restore the option, before saving.');
            if (!controller.querySelector('.field-required').checked) warn('The dropdown must be marked required, or applicants who skip it will never see this section.');
        }
    });
}

sectionsContainer.addEventListener('change', function (e) {
    const select = e.target.closest('.cond-field');
    if (select) {
        const section = select.closest('.form-section-card');
        section._cond.cardId = select.value;
        section._cond.values = [];
        refreshConditions();
        return;
    }
    if (e.target.closest('.section-condition')) return;
    refreshConditions();
});
sectionsContainer.addEventListener('input', function (e) {
    if (e.target.closest('.section-condition')) return;
    if (e.target.matches('.field-label, .field-options')) refreshConditions();
});
// Questions and sections added or removed also change what a rule can point at.
new MutationObserver(function (records) {
    if (records.some(r => !(r.target.closest && r.target.closest('.section-condition')))) refreshConditions();
}).observe(sectionsContainer, {childList: true, subtree: true});
const condKindSelect = document.getElementById('form_kind');
if (condKindSelect) condKindSelect.addEventListener('change', refreshConditions);
refreshConditions();

// Reads the builder's current state (title/description/banner/fields) into
// the same schema shape the backend stores — shared by the real save
// (submit handler below) and the Preview button (see #47), so there's only
// one place that knows how to read a field card off the DOM.

function buildSchemaFromForm() {
    const title = document.getElementById('form_title').value;
    const description = document.getElementById('form_description').value;
    const bannerImage = document.getElementById('banner_image').value;
    const useSections = useSectionsToggle.checked;

    const schema = {
        title,
        description,
        banner_image: bannerImage
    };

    const cards = Array.from(document.querySelectorAll('.field-card'));

    // Preserve every previously saved field name, including trashed fields.
    const used = new Set(savedFieldNames);
    cards.forEach(card => {
        if (card.dataset.fieldName) {
            used.add(card.dataset.fieldName);
        }
    });

    const makeName = function (label) {
        const base = label.toLowerCase()
            .replace(/[^a-z0-9]/g, '_')
            .replace(/_+/g, '_')
            .replace(/^_|_$/g, '') || 'field';

        let candidate = base;
        let n = 2;

        while (used.has(candidate)) {
            candidate = base + '_' + n++;
        }

        used.add(candidate);
        return candidate;
    };

    // Read a question without changing its existing configuration.
    const buildFieldData = function (card) {
        const label = card.querySelector('.field-label').value;
        const type = card.querySelector('.field-type').value;
        const isRequired = card.querySelector('.field-required').checked;

        let name = card.dataset.fieldName;

        if (!name) {
            name = makeName(label);
            card.dataset.fieldName = name;
        }

        const fieldData = {name, label, type, required: isRequired};
        if (type === 'file' && card.querySelector('.field-or-next').checked) fieldData.or_next = true;
        if (LENGTH_TYPES.includes(type)) {
            const min = card.querySelector('.field-min-length').value;
            const max = card.querySelector('.field-max-length').value;
            if (min) fieldData.min_length = Number(min);
            if (max) fieldData.max_length = Number(max);
        }

        if (OPTION_TYPES.includes(type)) {
            fieldData.options = card.querySelector('.field-options').value
                .split(',')
                .map(option => option.trim())
                .filter(option => option.length > 0);
        }

        if (OPTION_TYPES.includes(type)) {
            const alerts = Object.create(null);
            card.querySelector('.field-alerts').value.split('\n').map(line => line.trim()).filter(Boolean).forEach(line => {
                // The last "=" separates them: an answer may contain one. A line without it is sent as it is,
                // so the server can say what is wrong instead of it vanishing.
                const at = line.lastIndexOf('=');
                const answer = (at < 0 ? line : line.slice(0, at)).trim();
                const emails = at < 0 ? '' : line.slice(at + 1).trim();
                alerts[answer] = [alerts[answer], emails].filter(Boolean).join(', ');
            });
            if (Object.keys(alerts).length) fieldData.alerts = alerts;
        }

        return fieldData;
    };

    if (useSections) {
        schema.sections = [];

        document.querySelectorAll('.form-section-card').forEach((section, sectionIndex) => {
            const sectionData = {
                id: section.dataset.sectionId || ('section_' + (sectionIndex + 1)),
                title: section.querySelector('.section-title').value.trim(),
                description: section.querySelector('.section-description').value.trim(),
                fields: []
            };

            section.querySelectorAll('.field-card').forEach(card => {
                sectionData.fields.push(buildFieldData(card));
            });

            schema.sections.push(sectionData);
        });

        // "Show only when" rules, resolved after every question has its saved key (a new question only
        // gets one while the schema is being built). The server checks them again before saving.
        const kindSelect = document.getElementById('form_kind');
        if (!kindSelect || kindSelect.value !== 'feedback') {
            const sectionEls = document.querySelectorAll('.form-section-card');
            schema.sections.forEach((sectionData, i) => {
                const cond = sectionEls[i] && sectionEls[i]._cond;
                const controller = cond && cond.cardId ? document.getElementById(cond.cardId) : null;
                if (controller && controller.dataset.fieldName && cond.values.length) {
                    sectionData.show_if = {field: controller.dataset.fieldName, values: cond.values.slice()};
                }
            });
        }
    } else {
        // A flat schema deliberately has no "sections" key.
        // The existing FormModel handles this format.
        schema.fields = cards.map(buildFieldData);
    }

    return schema;
}


// A rule that can't be saved as written must stop the save, not be dropped (a dropped rule would
// quietly show the section to everyone).
function conditionProblem() {
    const kindSelect = document.getElementById('form_kind');
    if (kindSelect && kindSelect.value === 'feedback') return null;
    const sections = document.querySelectorAll('.form-section-card');
    for (const section of sections) {
        const cond = section._cond;
        if (!cond || !cond.cardId) continue;
        const name = (section.querySelector('.section-title') || {}).value || 'A section';
        const controller = document.getElementById(cond.cardId);
        if (!controller || controller.querySelector('.field-type').value !== 'select') {
            return `"${name}" depends on a question that was removed or is no longer a dropdown.`;
        }
        const options = dropdownOptions(controller);
        if (cond.values.some(v => !options.includes(v))) {
            return `"${name}" is set to show for an answer that is no longer one of the dropdown's options.`;
        }
        if (!cond.values.length) {
            return `"${name}" needs at least one answer ticked, or choose "Always show this section".`;
        }
        if (!controller.querySelector('.field-required').checked) {
            return `The dropdown that "${name}" depends on must be marked required.`;
        }
    }
    return null;
}

// Compile JSON on submit
if (builderForm) {
    builderForm.addEventListener('submit', function (e) {
        e.preventDefault();
        const condIssue = conditionProblem();
        if (condIssue) { alert(condIssue); return; }
        document.getElementById('schema_json_input').value = JSON.stringify(buildSchemaFromForm(), null, 2);
        this.submit();
    });
}

// Preview button — opens the real public-form template in a new tab against
// the builder's current, unsaved schema (see #47).
// Preview button — opens the real public-form template in a new tab
// against the builder's current, unsaved schema.
const previewFormBtn = document.getElementById('preview_form_btn');
const previewForm = document.getElementById('previewForm');

if (previewFormBtn && previewForm) {
    previewFormBtn.addEventListener('click', function () {
        const schema = buildSchemaFromForm();

        // Check for questions in either section-based or flat schema.
        const hasQuestions = schema.sections
            ? schema.sections.some(section => section.fields.length > 0)
            : Array.isArray(schema.fields) && schema.fields.length > 0;

        if (!hasQuestions) {
            window.alert('Add at least one question before previewing.');
            return;
        }

        document.getElementById('preview_schema_json_input').value = JSON.stringify(schema);
        previewForm.submit();
    });
}

// Question card buttons and the type dropdown carry data attributes instead of inline handlers.
sectionsContainer.addEventListener('click', function (e) {
    const btn = e.target.closest('[data-field-action]');
    if (!btn) return;
    const id = btn.dataset.fieldId;
    if (btn.dataset.fieldAction === 'up') moveField(id, -1);
    else if (btn.dataset.fieldAction === 'down') moveField(id, 1);
    else if (btn.dataset.fieldAction === 'remove') removeField(id);
});

sectionsContainer.addEventListener('change', function (e) {
    const select = e.target.closest('select.field-type');
    if (select) toggleOptions(select, select.dataset.fieldId);
});
