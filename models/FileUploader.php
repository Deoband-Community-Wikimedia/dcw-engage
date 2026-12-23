<?php
class FileUploader {
    private $uploadDir;
    private $maxSize = 10485760; // 10MB

    public function __construct($uploadDir = __DIR__ . '/../uploads/') {
        $this->uploadDir = $uploadDir;
        if (!is_dir($this->uploadDir)) {
            mkdir($this->uploadDir, 0755, true);
        }
    }

    /**
     * Allowed extensions and the content types a genuine file of that kind is detected as. The detected type
     * (read from the file's bytes, not its name) has to be one of the types listed for the extension it was
     * uploaded with, so a PNG renamed to ".pdf" is refused instead of stored as a PDF.
     */
    private const TYPES_BY_EXTENSION = [
        'pdf'  => ['application/pdf'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    ];

    /**
     * The lower-case extension to store, after checking the original name and the detected content type.
     *
     * The original name is only read, never stored (stored names are generated), so a name with several dots
     * ("my.resume.v2.pdf", "photo.final.jpg") is accepted: only the last part is the extension. Control
     * characters are ignored. Throws an Exception with a message fit to show the person.
     */
    public static function checkFile(string $originalName, string $detectedMime): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]/', '', $originalName);
        $ext = strtolower(pathinfo(basename(str_replace('\\', '/', $clean)), PATHINFO_EXTENSION));
        if (!isset(self::TYPES_BY_EXTENSION[$ext])) {
            throw new Exception("Invalid file extension. Allowed: " . implode(', ', array_keys(self::TYPES_BY_EXTENSION)));
        }
        if ($detectedMime === '' || !in_array($detectedMime, array_merge(...array_values(self::TYPES_BY_EXTENSION)), true)) {
            throw new Exception("Invalid file format. Detected MIME type is not allowed.");
        }
        if (!in_array($detectedMime, self::TYPES_BY_EXTENSION[$ext], true)) {
            throw new Exception("The file's content does not match its extension (.$ext). Save or export it again in that format.");
        }
        return $ext;
    }

    /**
     * Refuses a PDF that runs scripts or starts programs, and a DOCX that carries macros. This is not a virus
     * scan: it looks only for these things, and cannot see inside a PDF's compressed or encrypted parts.
     * Throws an Exception with a message fit to show the person.
     */
    public static function checkContent(string $path, string $ext): void
    {
        if ($ext === 'pdf') {
            $data = (string) file_get_contents($path);
            if (self::pdfHasActions($data)) {
                throw new Exception("This PDF contains scripts or launch actions, so it cannot be accepted. Print or export it to a new PDF and upload that.");
            }
        } elseif ($ext === 'docx') {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new Exception("This Word file could not be read. Save it again as .docx and upload that.");
            }
            $macros = stripos((string) $zip->getFromName('[Content_Types].xml'), 'vbaProject') !== false
                || stripos((string) $zip->getFromName('[Content_Types].xml'), 'macroEnabled') !== false;
            for ($i = 0; !$macros && $i < $zip->numFiles; $i++) {
                $macros = stripos((string) $zip->getNameIndex($i), 'vbaProject') !== false;
            }
            $zip->close();
            if ($macros) {
                throw new Exception("This Word file contains macros, so it cannot be accepted. Save it as a .docx without macros and upload that.");
            }
        }
    }

    /** Looks for script and launch actions in a PDF's plain objects. */
    private static function pdfHasActions(string $data): bool
    {
        // Stream data is skipped: it is mostly compressed, and random bytes there can look like a short name.
        $plain = '';
        $from = 0;
        while (preg_match('/(?<![A-Za-z])stream\r?\n/', $data, $m, PREG_OFFSET_CAPTURE, $from)) {
            $start = $m[0][1] + strlen($m[0][0]);
            $end = strpos($data, 'endstream', $start);
            if ($end === false) break;   // unclosed: keep the rest, so nothing hides behind a stray "stream"
            $plain .= substr($data, $from, $start - $from);
            $from = $end;
        }
        $plain .= substr($data, $from);

        // A name may spell any character as #xx ("/J#53" is "/JS").
        $plain = (string) preg_replace_callback('/#([0-9A-Fa-f]{2})/', fn($m) => chr(hexdec($m[1])), $plain);

        // An action of one of these types, or a script given to /JS. A web address containing "/JS/" is neither.
        return (bool) preg_match('~/S\s*/(?:JavaScript|Launch)(?![A-Za-z0-9])|/JS\s*(?:\(|<|\d+\s+\d+\s+R)~', $plain);
    }

    /**
     * Stored file name: application_<TRACKING-ID>_<field>_<random>.<ext>. It holds no applicant name and no
     * member ID. $reference is the tracking ID when the caller has one (new applications reserve theirs before
     * uploading); without one, as for a first reimbursement claim, the name carries "new". The random part keeps names
     * unguessable and stops a second upload to the same field overwriting the first.
     */
    public static function storedName(string $reference, string $fieldName, string $ext, string $random): string
    {
        $ref = preg_match('/^[A-Za-z0-9]{1,6}-[A-Za-z0-9-]{1,40}\z/', $reference) ? strtoupper($reference) : 'new';
        $field = trim(preg_replace('/[^a-zA-Z0-9_-]/', '_', strtolower($fieldName)), '_');
        if ($field === '') $field = 'file';
        return sprintf('application_%s_%s_%s.%s', $ref, substr($field, 0, 60), $random, $ext);
    }

    /**
     * Validate one uploaded file and move it into the uploads folder. Returns its path ('uploads/...'), or null
     * when the optional field was left empty. $reference is the tracking ID if known, otherwise ''.
     * $formSlug is accepted for older callers and no longer appears in the file name.
     */
    public function handleUpload($fileArray, $fieldName, $reference = '', $formSlug = '') {
        if (!isset($fileArray['error']) || is_array($fileArray['error'])) {
            throw new Exception("Invalid file structure for field: $fieldName");
        }

        switch ($fileArray['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_NO_FILE:
                return null; // Optional fields won't upload
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw new Exception("File exceeded maximum size (10MB).");
            default:
                throw new Exception("Unknown upload error.");
        }

        if ($fileArray['size'] > $this->maxSize) {
            throw new Exception("File exceeded maximum size (10MB).");
        }

        // Real content type from the file's bytes, checked against the extension it was uploaded with.
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($fileArray['tmp_name']);
        $ext = self::checkFile((string) ($fileArray['name'] ?? ''), $mime);
        self::checkContent((string) $fileArray['tmp_name'], $ext);

        $newFileName = self::storedName((string) $reference, (string) $fieldName, $ext, bin2hex(random_bytes(8)));
        $destination = $this->uploadDir . $newFileName;

        if (!move_uploaded_file($fileArray['tmp_name'], $destination)) {
            throw new Exception("Failed to move uploaded file.");
        }

        return 'uploads/' . $newFileName;
    }
}
