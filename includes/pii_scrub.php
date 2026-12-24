<?php
/**
 * DCW Engage - PII scrubbing helpers.
 *
 * The decisions cron/scrub_pii.php makes about a single application, kept free of any database or
 * filesystem writes so they can be tested (tests/phpunit/unit/PiiScrubTest.php) and so --dry-run can run the very same
 * code as a real run.
 */
final class PiiScrub {
    /**
     * Turn a stored 'uploads/...' value into an absolute path inside the upload directory, or null if it
     * does not resolve to a real file within it. Guards against a stored value trying to escape the uploads
     * folder (for example 'uploads/../config.php').
     *
     * @param mixed       $value      a form_data value
     * @param string|false $uploadDir realpath() of the uploads folder
     * @param string      $root       app root that stored values are relative to
     */
    public static function resolveUploadPath($value, $uploadDir, string $root): ?string {
        if (!is_string($value) || strpos($value, 'uploads/') !== 0 || $uploadDir === false) {
            return null;
        }
        $full = realpath(rtrim($root, '/\\') . '/' . $value);
        if ($full === false || strpos($full, $uploadDir . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }
        return $full;
    }

    /**
     * What a scrubbed form_data looks like, and which files go with it.
     *
     * A value that points at an uploaded file becomes '[FILE_DELETED]' and its path is returned so the caller
     * can delete the file once the row is saved. Every other answer is treated as potential PII and becomes
     * '[REDACTED_PII]': redacting by value rather than by a list of field names means a personal field the
     * organizer named something unexpected (father_name, dob, city, ...) is still cleaned.
     *
     * Data that is not an array (a row whose JSON could not be decoded) is returned unchanged with no files.
     *
     * @param mixed       $formData     json_decode()d form_data
     * @param string|false $uploadDir
     * @return array{0: mixed, 1: string[]} [scrubbed data, absolute paths of files to delete]
     */
    public static function redactFormData($formData, $uploadDir, string $root): array {
        $files = [];
        if (!is_array($formData)) {
            return [$formData, $files];
        }
        foreach ($formData as $key => $value) {
            $filePath = self::resolveUploadPath($value, $uploadDir, $root);
            if ($filePath !== null) {
                $files[] = $filePath;
                $formData[$key] = '[FILE_DELETED]';
                continue;
            }
            $formData[$key] = '[REDACTED_PII]';
        }
        return [$formData, $files];
    }
}
