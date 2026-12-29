<?php
/** PII scrub for feedback responses. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

const SCRUB_DROP_ANSWERS = false;

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../models/FeedbackModel.php';

$months = FeedbackModel::retentionMonths();
$count  = (new FeedbackModel())->scrubOlderThan($months, SCRUB_DROP_ANSWERS);

echo date('c') . " feedback scrub: $count response(s) older than $months months anonymised.\n";

require_once __DIR__ . '/../models/EmailVerificationModel.php';
$vCount = (new EmailVerificationModel())->purgeFeedbackRows();
echo date('c') . " feedback scrub: $vCount verification row(s) deleted.\n";
