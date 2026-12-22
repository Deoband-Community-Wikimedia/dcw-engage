<?php
/**
 * Server-side validation errors for the public forms, marked up the same way assets/js/a11y.js marks up
 * browser validation: a message tied to its field (aria-invalid + aria-describedby) and a summary of links.
 * $errors is the usual [field name => message] array.
 */

/** The id a summary link should jump to for this field. */
function engage_field_id(array $field): string
{
    $name = (string) ($field['name'] ?? '');
    return match ($field['type'] ?? 'text') {
        'file'           => 'file_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $name),
        'checkbox_group', 'radio', 'rating' => $name . '-group',
        default          => $name,
    };
}

/** Attributes for the control (every box of a checkbox group). Empty when the field has no error. */
function engage_field_aria(array $errors, string $name, string $id): string
{
    if (empty($errors[$name])) return '';
    return ' aria-invalid="true" aria-describedby="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '-server-error"';
}

/** The message under the field. The "-server-error" id cannot collide with a11y.js's "-error" notes. */
function engage_field_error(array $errors, string $name, string $id): string
{
    if (empty($errors[$name])) return '';
    return '<span class="field-error" id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '-server-error">'
        . htmlspecialchars((string) $errors[$name], ENT_QUOTES, 'UTF-8') . '</span>';
}

/** Summary for the top of the form, in page order. Errors for fields not on the page are not listed here. */
function engage_error_summary(array $errors, array $sections): string
{
    $items = '';
    $count = 0;
    foreach ($sections as $section) {
        foreach ($section['fields'] ?? [] as $field) {
            $msg = $errors[(string) ($field['name'] ?? '')] ?? null;
            if (!is_string($msg) || $msg === '') continue;
            $count++;
            $items .= '<li><a href="#' . htmlspecialchars(engage_field_id($field), ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</a></li>';
        }
    }
    if ($count === 0) return '';
    $title = $count === 1 ? 'There is 1 problem with this form' : "There are $count problems with this form";
    return '<div class="error-summary" data-server tabindex="-1" role="group" aria-labelledby="server-errors-title">'
        . '<p class="error-summary-title" id="server-errors-title">' . $title . '</p><ul>' . $items . '</ul></div>';
}
