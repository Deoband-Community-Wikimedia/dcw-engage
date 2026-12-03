<?php
/**
 * DCW Engage - the gadget loan agreement shown to a member before a loan starts.
 *
 * DRAFT for review by the DCW team or a legal adviser. The figures in clause 3, 7 and 8 (12 months, 48 hours,
 * 7 days) and the cost wording in clause 7 are placeholders: change them here.
 * Whenever the wording changes in substance, raise ASSET_AGREEMENT_VERSION. Each loan stores the version
 * the member accepted, so old loans keep pointing at the text they agreed to.
 */
const ASSET_AGREEMENT_VERSION = 1;

/** Trusted HTML (no user input in it). */
function asset_agreement_html(): string
{
    return <<<'HTML'
<ol class="ga-agree">
<li><strong>Ownership.</strong> The gadget belongs to Deoband Community Wikimedia (DCW) and stays its property throughout. You hold it as a loan only, and may not sell, pledge, rent out, give away or lend it to anyone else.</li>
<li><strong>Purpose.</strong> You will use the gadget mainly for Wikimedia and DCW-related work, such as editing, uploading to Wikimedia Commons, training and events. Other use is fine only if it does not get in the way of this purpose.</li>
<li><strong>Term.</strong> The loan starts when you accept this agreement and runs for 12 months. DCW may renew it. It can end earlier under clause 8.</li>
<li><strong>Quarterly report.</strong> Each quarter you will submit a short usage report in your member dashboard by the due date: where and how the gadget was used, its condition, and whether you still need it. A missing report may lead to a recall (clause 8) and may stop further loans.</li>
<li><strong>Care and condition.</strong> You will take reasonable care of the gadget and keep it with its accessories. You will not open it, have it repaired by a third party or change its hardware without DCW's agreement. Normal wear and tear is expected.</li>
<li><strong>Software and data.</strong> You will keep the software reasonably up to date and will not install pirated software. Remove your personal data before returning the gadget; DCW will reset it after it is returned. DCW is not responsible for your personal data on it.</li>
<li><strong>Loss, theft and damage.</strong> Tell DCW within 48 hours of finding that the gadget is lost, stolen or damaged. For theft, file a police report and share its reference number. If loss or damage is caused by carelessness, DCW will discuss the outcome with you case by case.</li>
<li><strong>Recall and return.</strong> DCW may ask for the gadget back at any time, for example if you stop taking part, do not submit reports, the project ends or the gadget is needed elsewhere. You will hand it back in person within 7 days of the notice, with all accessories. DCW will record its condition on receipt and compare it with its condition when it was issued to you.</li>
<li><strong>Breach.</strong> If you break this agreement, DCW may recall the gadget and may decline further loans or other benefits.</li>
<li><strong>Privacy.</strong> DCW uses your details only to manage this loan. Your name is not published on public gadget pages.</li>
<li><strong>Acceptance.</strong> By accepting, you confirm that you have read and understood this agreement, that the condition and accessories recorded at handover are correct, and that you agree to it. Your acceptance is recorded with the date, the time and the version of this text.</li>
</ol>
HTML;
}
