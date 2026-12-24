<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the attachment file name in includes/mail/MemberMessageMail.php. No framework, no database, no
 * config.php needed (attachmentName() is pure):
 *
 * The name is what the member receives AND what the audit log records, because both come from
 * attachmentName(); these checks pin down what that name is. Exits with status 1 if any check fails.
 * Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class MemberMessageTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/mail/MemberMessageMail.php';

        $failures = 0;
        $checks = 0;
        function nameFor($member, array $att): string {
            return MemberMessageMail::attachmentName($member, $att);
        }

        // --- the three preset document types ---------------------------------------------------------------------
        check('support_letter', nameFor('Asha Verma', ['doc_type' => 'support_letter']) === 'Asha Verma - Support Letter.pdf');
        check('certificate',    nameFor('Asha Verma', ['doc_type' => 'certificate'])    === 'Asha Verma - Certificate.pdf');
        check('statement',      nameFor('Asha Verma', ['doc_type' => 'statement'])      === 'Asha Verma - Statement.pdf');

        // --- an unknown or missing type falls back to "Document" -------------------------------------------------
        check('invalid doc_type: Document', nameFor('Asha Verma', ['doc_type' => 'invoice']) === 'Asha Verma - Document.pdf');
        check('missing doc_type: Document', nameFor('Asha Verma', []) === 'Asha Verma - Document.pdf');
        check('typed text is ignored unless the type is "other"',
            nameFor('Asha Verma', ['doc_type' => 'certificate', 'doc_other' => 'Secret plan']) === 'Asha Verma - Certificate.pdf');
        check('typed text with an unknown type is ignored too',
            nameFor('Asha Verma', ['doc_type' => 'nope', 'doc_other' => 'Secret plan']) === 'Asha Verma - Document.pdf');

        // --- "other": typed name, or "Document" when it is empty ---------------------------------------------------
        check('other + empty text: Document', nameFor('Asha Verma', ['doc_type' => 'other', 'doc_other' => '']) === 'Asha Verma - Document.pdf');
        check('other + only spaces: Document', nameFor('Asha Verma', ['doc_type' => 'other', 'doc_other' => "  \t "]) === 'Asha Verma - Document.pdf');
        check('other + no text key: Document', nameFor('Asha Verma', ['doc_type' => 'other']) === 'Asha Verma - Document.pdf');
        check('other + typed name is used as typed',
            nameFor('Asha Verma', ['doc_type' => 'other', 'doc_other' => 'Bonafide Letter']) === 'Asha Verma - Bonafide Letter.pdf');
        check('a typed ".pdf" is not doubled',
            nameFor('Asha Verma', ['doc_type' => 'other', 'doc_other' => 'Bonafide Letter.PDF']) === 'Asha Verma - Bonafide Letter.pdf');

        // --- the file name can never carry a path, a quote or a line break --------------------------------------------
        $nasty = nameFor("Asha\r\nVerma", ['doc_type' => 'other', 'doc_other' => "../evil/na\"me*?<>|\\x.pdf"]);
        check('no path separators, quotes or wildcard characters', preg_match('#[\\\\/:*?"<>|\']#', $nasty) === 0);
        check('no control characters', preg_match('/[\x00-\x1F\x7F]/', $nasty) === 0);
        check('exactly one .pdf, at the end', substr($nasty, -4) === '.pdf' && substr_count(strtolower($nasty), '.pdf') === 1);
        check('a line break in the member name becomes a space', strpos($nasty, 'Asha Verma - ') === 0);

        // --- the member's name is cleaned like the greeting: a typed age is dropped --------------------------------------
        check('"Name, 20" loses the age', nameFor('Asha Verma, 20', ['doc_type' => 'statement']) === 'Asha Verma - Statement.pdf');
        check('no member name: just the document name', nameFor('', ['doc_type' => 'statement']) === 'Statement.pdf');
        check('a name that was only an age: just the document name', nameFor('20', ['doc_type' => 'statement']) === 'Statement.pdf');
        check('accents and non-Latin letters are kept', nameFor('Zoë Çelik', ['doc_type' => 'statement']) === 'Zoë Çelik - Statement.pdf'
            && nameFor('आशा वर्मा', ['doc_type' => 'statement']) === 'आशा वर्मा - Statement.pdf');

        // --- length: at most 80 characters including ".pdf" -----------------------------------------------------------
        $longLabel  = nameFor('Asha Verma', ['doc_type' => 'other', 'doc_other' => str_repeat('L', 200)]);
        $longMember = nameFor(str_repeat('M', 200), ['doc_type' => 'support_letter']);
        $bothLong   = nameFor(str_repeat('M', 200), ['doc_type' => 'other', 'doc_other' => str_repeat('L', 200)]);
        check('long document name: within 80 characters, still ends in .pdf', mb_strlen($longLabel) <= 80 && substr($longLabel, -4) === '.pdf');
        check('long member name: within 80 characters, document name kept intact',
            mb_strlen($longMember) <= 80 && substr($longMember, -strlen(' - Support Letter.pdf')) === ' - Support Letter.pdf');
        check('both long: within 80 characters', mb_strlen($bothLong) <= 80 && substr($bothLong, -4) === '.pdf');
    }
}
