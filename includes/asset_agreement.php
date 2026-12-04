<?php
/**
 * DCW Engage - the gadget loan agreement shown to a member before a loan starts.
 *
 */
const ASSET_AGREEMENT_VERSION = 1;

/** Trusted HTML (no user input in it). */
function asset_agreement_html(): string
{
    return <<<'HTML'
<ol class="ga-agree">
<li><strong>Ownership.</strong> The gadget belongs to Deoband Community Wikimedia (DCW) and remains its property throughout. You hold it on loan only, and may not sell, pledge, rent out, gift or lend it to anyone else.</li>
<li><strong>Purpose.</strong> You will use the gadget primarily for Wikimedia and DCW-related activities, such as editing, uploading to Wikimedia Commons, training and events. Incidental personal use is permitted only so long as it does not interfere with this purpose.</li>
<li><strong>Term.</strong> The loan begins when you accept this agreement and runs for 12 months. DCW may renew it, or end it earlier under clause 8.</li>
<li><strong>Quarterly report.</strong> Every quarter, you will submit a brief usage report in your member dashboard by the due date covering where and how the gadget was used, its condition, and whether you still require it. Missing a report may result in a recall (clause 8) and may restrict future loans.</li>
<li><strong>Care and condition.</strong> You will take reasonable care of the gadget and keep it together with all its accessories. You must not open the device, have it repaired by a third party, or alter its hardware without DCW's prior consent. Normal wear and tear is expected.</li>
<li><strong>Software and data.</strong> You will keep the software reasonably up to date and must not install pirated software. Please back up and remove your personal data before returning the gadget; DCW will reset it after return. DCW is not responsible for any personal data left on the device.</li>
<li><strong>Reporting and compensation.</strong> Inform DCW within 6 hours of discovering that the gadget is lost, stolen or damaged. In case of theft, lodge a police complaint/FIR and share the reference or FIR number. Because the gadget is a resource of a volunteer community, you will compensate DCW for any loss, theft or damage, and for anything else caused by your negligence.</li>
<li><strong>Recall and return.</strong> DCW may recall the gadget at any time—for instance, if you stop participating, fail to submit reports, the project concludes, or the gadget is needed elsewhere. You will return it in person within 7 days of notice, along with all accessories. DCW will record its condition upon receipt and compare it against its condition at the time of issue.</li>
<li><strong>Breach.</strong> If you breach this agreement, DCW may recall the gadget and may decline future loans or other benefits.</li>
<li><strong>Privacy.</strong> DCW uses your details solely to administer this loan. Your name is not published on public gadget pages.</li>
<li><strong>Acceptance.</strong> By accepting, you confirm that you have read and understood this agreement, that the condition and accessories recorded at handover are accurate, and that you agree to its terms. Your acceptance is recorded along with the date, time and version of this text.</li>
</ol>
HTML;
}
