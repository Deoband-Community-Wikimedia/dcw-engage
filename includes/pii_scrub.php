<?php
/** PII scrubbing helpers. */
final class PiiScrub {
    /**
     * Resolves a stored upload path, or null if it is not a real file in the upload folder.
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
