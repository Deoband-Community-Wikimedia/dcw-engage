<?php
/**
 * DCW Engage - the radio and rating question types on public forms.
 *
 * Both are a set of radio buttons that posts one string: 'radio' offers the question's own options,
 * 'rating' a fixed 1 to 5 scale. The application form, the resume page and the feedback form share
 * this markup. The server checks the posted value in FormModel and FeedbackModel.
 */
require_once __DIR__ . '/field_errors.php';
require_once __DIR__ . '/../models/FormModel.php';
require_once __DIR__ . '/wikitext.php';

/**
 * The question label and its buttons.
 *
 * @param mixed  $selected    the posted or saved answer; anything but one of the choices selects nothing
 * @param string $groupClass  the page's class for a stacked list of options
 * @param string $optionClass the page's class for one stacked option ('' for none)
 */
function engage_choice_field(array $field, $selected, array $errors, string $groupClass, string $optionClass = '', bool $disabled = false): string
{
    $e = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $name     = (string) ($field['name'] ?? '');
    $isRating = ($field['type'] ?? '') === 'rating';
    $required = !empty($field['required']);
    $id       = engage_field_id($field);

    $label = MiniWikiText::inline($e($field['label'] ?? $name));
    $star  = $required && !$disabled ? ' <span class="req-star">*</span>' : '';
    $html  = '<span class="lbl" id="' . $e($name) . '-label">' . $label . $star . '</span>';
    if ($isRating) {
        $html .= '<span class="hint" id="' . $e($name) . '-hint">1 is the lowest, ' . count(FormModel::RATING_VALUES) . ' is the highest.</span>';
    }

    $html .= '<div class="' . $e($isRating ? 'choices' : $groupClass) . '" role="radiogroup" aria-labelledby="' . $e($name) . '-label"'
          . ($isRating ? ' aria-describedby="' . $e($name) . '-hint"' : '')
          . ' id="' . $e($id) . '" tabindex="-1">';
    foreach (FormModel::choicesFor($field) as $choice) {
        $class = !$isRating && $optionClass !== '' ? ' class="' . $e($optionClass) . '"' : '';
        $html .= '<label' . $class . '><input type="radio" name="' . $e($name) . '" value="' . $e($choice) . '"'
              . engage_field_aria($errors, $name, $id)
              . (is_string($selected) && $selected === $choice ? ' checked' : '')
              . ($required ? ' required' : '')
              . ($disabled ? ' disabled' : '')
              . '> <span>' . $e($choice) . '</span></label>';
    }
    return $html . '</div>';
}
