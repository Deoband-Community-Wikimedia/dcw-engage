<?php
/**
- DCW Engage - the gadget loan agreement shown to a member before a loan starts.
- One common agreement for every kind of gadget (laptop, projector, tripod, etc.).
 */
const ASSET_AGREEMENT_VERSION = 1;

/** Trusted HTML (no user input in it). */
function asset_agreement_html(): string
{
    return <<<'HTML'
<ol class="ga-agree">
<li><strong>Ownership.</strong> The gadget is and shall remain the sole property of Deoband Community Wikimedia (DCW) at all times. You hold the equipment strictly on loan and shall not sell, pledge, sublet, gift, or transfer custody of it to any third party.</li>
<li><strong>Permitted Purpose.</strong> You shall use the gadget primarily for the approved purpose for which it has been issued, in furtherance of Wikimedia and DCW activities, and strictly in accordance with its intended operational use. Incidental personal use is permissible only to the extent that it does not interfere with or compromise the primary purpose.</li>
<li><strong>Term of Loan.</strong> The loan commences upon your acceptance of this agreement and shall remain valid for a period of 12 months, unless renewed by DCW or terminated earlier in accordance with Clause 8.</li>
<li><strong>Quarterly Reporting.</strong> You shall submit a brief quarterly usage report via your member dashboard on or before the stipulated due date, detailing the location and manner of use, the physical condition of the gadget, and your continued requirement for it. Failure to submit timely reports may result in immediate recall of the gadget (Clause 8) and may affect your eligibility for future loans.</li>
<li><strong>Care and Maintenance.</strong> You shall exercise due diligence in handling, storing, and transporting the gadget safely, and ensure that all issued accessories are kept intact. You shall not dismantle, modify, or undertake any third-party repairs on the equipment without the prior written consent of DCW. Reasonable wear and tear resulting from normal usage is excepted.</li>
<li><strong>Software and Data Management.</strong> Where applicable, you shall keep the gadget's software reasonably updated and refrain from installing any unauthorised or pirated software. You are required to back up and permanently erase all personal data prior to returning the gadget. DCW reserves the right to format or reset the device upon return and shall bear no liability for any personal data left on the device or its storage media.</li>
<li><strong>Loss, Damage, and Indemnification.</strong> You shall notify DCW within 6 hours of becoming aware of any loss, theft, or damage to the gadget. In the event of theft, you must promptly lodge a First Information Report (FIR) or police complaint and furnish a copy or reference number to DCW. As this equipment is a shared resource of a volunteer-driven community, you undertake to indemnify and compensate DCW for any loss, theft, or damage, or any other liability arising out of your negligence.</li>
<li><strong>Recall and Return.</strong> DCW reserves the right to recall the gadget at any time, including, without limitation, upon cessation of your active participation, non-submission of mandatory reports, completion of the project, or urgent community requirement. Upon receiving a recall notice, you shall return the gadget in person within 7 days, complete with all accessories. DCW shall inspect and document the condition of the gadget upon receipt against the condition recorded at the time of handover.</li>
<li><strong>Breach of Terms.</strong> Any violation of the terms of this agreement shall entitle DCW to immediately recall the gadget and disqualify you from future equipment loans or associated community privileges.</li>
<li><strong>Data Privacy.</strong> Your personal particulars shall be utilised by DCW solely for the administration and record-keeping of this loan. Your name shall not be displayed on publicly accessible gadget pages.</li>
<li><strong>Acceptance and Record.</strong> By accepting this agreement, you acknowledge that you have read, understood, and agreed to abide by all the terms stipulated herein, and confirm that the condition of the gadget and the list of accessories recorded at the time of handover are accurate. Your electronic acceptance shall be logged along with the date, timestamp, and version number of this agreement.</li>
</ol>
HTML;
}
