<?php
// includes/mailer.php

require_once __DIR__ . '/mail/CoreMail.php';
require_once __DIR__ . '/mail/ApplicationMail.php';
require_once __DIR__ . '/mail/OrganizerAccountMail.php';
require_once __DIR__ . '/mail/ReimbursementMail.php';
require_once __DIR__ . '/mail/InternetSupportMail.php';
require_once __DIR__ . '/mail/MemberSupportMail.php';
require_once __DIR__ . '/mail/MemberMessageMail.php';
require_once __DIR__ . '/mail/PointsMail.php';
require_once __DIR__ . '/mail/ContestMail.php';
require_once __DIR__ . '/mail/FinanceMail.php';
require_once __DIR__ . '/mail/membership_mailer.php';
require_once __DIR__ . '/mail/feedback_mailer.php';
require_once __DIR__ . '/mail/AssetMail.php';

class Mailer {
    public static function formatExpiryIST($utcDatetime) { return CoreMail::formatExpiryIST($utcDatetime); }

    // --- Applications -------------------------------------------------------
    public static function sendEmailVerification(...$a)   { return ApplicationMail::emailVerification(...$a); }
    public static function sendMagicLink(...$a)           { return ApplicationMail::magicLink(...$a); }
    // $revised = true when staff sent the application back and the applicant has resubmitted it.
    public static function sendApplicationReceived(...$a) { return ApplicationMail::received(...$a); }
    public static function sendStatusUpdate(...$a)        { return ApplicationMail::statusUpdate(...$a); }
    // "Needs information": what the organizer needs + the one-time /resume/<token> link.
    public static function sendSentBack(...$a)            { return ApplicationMail::sentBack(...$a); }
    // "Create a new link" on an application waiting on the applicant.
    public static function sendResumeLink(...$a)          { return ApplicationMail::resumeLink(...$a); }
    // Swag: "your parcel has been dispatched" with courier and consignment number.
    public static function sendDispatched(...$a)          { return ApplicationMail::dispatched(...$a); }
    // $revised = true tells organizers it is a resubmission of an application they sent back.
    public static function sendOrganizerAlert(...$a)      { return ApplicationMail::organizerAlert(...$a); }
    // Scholarship award confirmation (see models/AwardConfirmationModel.php).
    public static function sendConfirmReminder(...$a)     { return ApplicationMail::confirmReminder(...$a); }
    // ($email, $name, $formTitle, $response ['confirmed'|'declined'], $deadlineLabel, $url, $replyTo, $replyToName = '')
    public static function sendAwardReceipt(...$a)        { return ApplicationMail::awardReceipt(...$a); }
    // ($notifyEmails, $name, $trackingId, $formTitle, $reason, $reviewUrl)   tells organizers a place is free
    public static function sendAwardDeclinedAlert(...$a)  { return ApplicationMail::awardDeclinedAlert(...$a); }

    // Feedback forms ($email, $name, $formTitle) Receipt only: no tracking ID, no link.
    public static function sendFeedbackReceipt(...$a)     { return FeedbackMailer::sendReceipt(...$a); }
    // Tells a form's notify_emails about a new application.
    public static function sendFeedbackAlert(...$a)       { return FeedbackMailer::sendOrganizerAlert(...$a); }

    // --- Organizer accounts -------------------------------------------------
    public static function sendOrganizerInvite(...$a)     { return OrganizerAccountMail::invite(...$a); }
    public static function sendPasswordReset(...$a)       { return OrganizerAccountMail::passwordReset(...$a); }
    public static function sendTeamAgreement(...$a)       { return OrganizerAccountMail::agreement(...$a); }

    // Contest winners ($email, $name, $contest, $place, $link)
    public static function sendContestWinner(...$a)       { return ContestMail::winner(...$a); }

    // Reimbursements (members only) ($email, $applicantName, $trackingId, $eventTitle)
    public static function sendReimbursementReceived(...$a)     { return ReimbursementMail::received(...$a); }
    // $amountPaise / $amountNote are used for 'Approved for Payment' and 'Paid'.
    public static function sendReimbursementStatusUpdate(...$a) { return ReimbursementMail::statusUpdate(...$a); }

    // Internet support (members only) ($email, $applicantName, $trackingId)
    public static function sendInternetReceived(...$a)       { return InternetSupportMail::received(...$a); }
    // $amountPaise / $amountNote are used for 'Approved for Support' and 'Awaiting Receipt'.
    public static function sendInternetStatusUpdate(...$a)   { return InternetSupportMail::statusUpdate(...$a); }

    // Member support where $kind is 'reply' or 'status'.
    public static function sendMemberTicketUpdate(...$a)     { return MemberSupportMail::update(...$a); }

    // Staff message to a member $attachment is null or ['path' => temp file, 'name' => shown file name, 'type' => MIME type].
    public static function sendMemberMessage(...$a)          { return MemberMessageMail::send(...$a); }

    // Goodies (member points) ($email, $memberName, $trackingId, $kind) $kind = approved | rejected | info.
    public static function sendPointClaimUpdate(...$a)       { return PointsMail::claimUpdate(...$a); }
    // Email: goodies order received.
    public static function sendOrderPlaced(...$a)            { return PointsMail::orderPlaced(...$a); }
    // $lines = the units really being sent.
    public static function sendOrderDispatched(...$a)        { return PointsMail::orderDispatched(...$a); }
    // Email: goodies order dispatched.
    public static function sendOrderRefunded(...$a)          { return PointsMail::orderRefunded(...$a); }
    // ($email, $memberName, $trackingId, $lines, $points). The whole order was cancelled; $points = everything credited back.
    public static function sendOrderCancelled(...$a)         { return PointsMail::orderCancelled(...$a); }

    // Gadgets (loans) ($email, $memberName, $tag, $gadgetName).
    public static function sendAssetIssued(...$a)            { return AssetMail::issued(...$a); }
    // ($email, $memberName, $tag, $gadgetName, $issuedLabel). Staff reminder to a member who has not yet accepted the agreement.
    public static function sendAssetAckReminder(...$a)       { return AssetMail::ackReminder(...$a); }
    // ($email, $memberName, $trackingId, $kind) $kind = approved | rejected | info | expired. Never contains the reviewer's words.
    public static function sendAssetRequestUpdate(...$a)     { return AssetMail::requestUpdate(...$a); }
    // ($email, $memberName, $tag, $kind, $dueLabel) $kind = open | soon | due | late.
    public static function sendAssetReportReminder(...$a)    { return AssetMail::reportReminder(...$a); }
    // ($emails, $rows) one alert to support reviewers and owners: reports 14 days overdue.
    public static function sendAssetStaffAlert(...$a)        { return AssetMail::staffAlert(...$a); }
    // ($email, $memberName, $tag, $gadgetName). The gadget was received back.
    public static function sendAssetReturned(...$a)          { return AssetMail::returned(...$a); }
    // ($email, $memberName, $tag, $gadgetName, $dueLabel, $reasonLabel, $policy). DCW asked for the gadget back.
    public static function sendAssetRecall(...$a)            { return AssetMail::recallNotice(...$a); }
    // ($email, $memberName, $tag, $kind, $dueLabel, $policy) $kind = soon | late | final. $policy = the default warning applies.
    public static function sendAssetRecallReminder(...$a)    { return AssetMail::recallReminder(...$a); }
    // ($emails, $rows) owners only: recalls 7 days past their date.
    public static function sendAssetStaffRecallAlert(...$a)  { return AssetMail::staffRecallAlert(...$a); }
    // ($email, $memberName, $tag). Generic "you have a new message" for a recall chat: no text, no names.
    public static function sendAssetChatNotice(...$a)        { return AssetMail::chatNotice(...$a); }
    // ($email, $memberName, $tag, $kind, $dueLabel) $kind = assigned | cleared | cancelled | delivered. To the member collecting.
    public static function sendAssetPickupUpdate(...$a)      { return AssetMail::pickupUpdate(...$a); }
    // ($email, $memberName, $tag, $dueLabel, $daysLate, $policy) staff reminded a holder of an overdue recall.
    public static function sendAssetOverdueReminder(...$a)   { return AssetMail::overdueReminder(...$a); }
    // ($email, $memberName, $tag) the loan agreement was updated: please review and accept.
    public static function sendAssetAgreementUpdate(...$a)   { return AssetMail::agreementUpdate(...$a); }
    // ($email, $memberName, $tag) a default was recorded / lifted.
    public static function sendAssetDefaultNotice(...$a)     { return AssetMail::defaultNotice(...$a); }
    public static function sendAssetDefaultCleared(...$a)    { return AssetMail::defaultCleared(...$a); }
    // ($emails, $rows) rows: tag, gadget, issue. Pickups that need the DCW team.
    public static function sendAssetStaffChatAlert(...$a)    { return AssetMail::staffChatAlert(...$a); }
}
