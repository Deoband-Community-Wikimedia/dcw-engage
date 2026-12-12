<?php
/**
 * DCW Engage - the gadget loan agreement shown to a member before a loan starts.
 * One common agreement for every kind of gadget (laptop, projector, tripod, etc.).
 */
const ASSET_AGREEMENT_VERSION = 3;
/** Version of the acknowledgement a member accepts when collecting a gadget on DCW's behalf. */
const ASSET_PICKER_ACK_VERSION = 1;

/** Trusted HTML (no user input in it). */
function asset_agreement_html(): string
{
    return <<<'HTML'
<ol class="ga-agree">
<li><strong>Ownership.</strong> The gadget is and shall remain the sole property of Deoband Community Wikimedia (DCW) at all times. You hold the equipment strictly on loan and shall not sell, pledge, sublet, gift or transfer custody of it to any third party, except to a member whom DCW has asked in writing through the portal to collect it on its behalf (Clause 8).</li>
<li><strong>Permitted Purpose.</strong> You shall use the gadget primarily for the approved purpose for which it has been issued, in furtherance of Wikimedia and DCW activities, and strictly in accordance with its intended operational use. Incidental personal use is permitted only to the extent that it does not interfere with or compromise the primary purpose.</li>
<li><strong>Term of Loan.</strong> The loan commences upon your acceptance of this agreement and shall remain valid for a period of 12 months, unless renewed by DCW or terminated earlier in accordance with Clause 8.</li>
<li><strong>Quarterly Reporting.</strong> You shall submit a brief quarterly usage report via your member dashboard on or before the stipulated due date, detailing the location and manner of use, the physical condition of the gadget and your continued requirement for it. Failure to submit timely reports may result in immediate recall of the gadget (Clause 8) and may affect your eligibility for future loans.</li>
<li><strong>Care and Maintenance.</strong> You shall exercise due diligence in handling, storing and transporting the gadget safely, and ensure that all issued accessories are kept intact. You shall not dismantle, modify or undertake any third-party repairs on the equipment without the prior written consent of DCW. Reasonable wear and tear resulting from normal usage is excepted.</li>
<li><strong>Software and Data Management.</strong> Where applicable, you shall keep the gadget's software reasonably updated and refrain from installing any unauthorised or pirated software. You are required to back up and permanently erase all personal data prior to returning the gadget. DCW reserves the right to format or reset the device upon return and shall bear no liability for any personal data left on the device or its storage media.</li>
<li><strong>Loss, Damage and Indemnification.</strong> You shall notify DCW within 6 hours of becoming aware of any loss, theft or damage to the gadget. In the event of theft, you must promptly lodge a First Information Report (FIR) or police complaint and furnish a copy or reference number to DCW. As this equipment is a shared resource of a volunteer-driven community, you undertake to indemnify and compensate DCW for any loss, theft or damage, or any other liability arising out of your negligence.</li>
<li><strong>Recall and Return.</strong> DCW reserves the right to recall the gadget at any time, including, without limitation, upon cessation of your active participation, non-submission of mandatory reports, completion of the project or urgent community requirement. Upon receiving a recall notice, you shall return the gadget within 7 days, complete with all accessories, either in person to DCW or by handing it over to the member DCW has named to collect it on its behalf. You remain responsible for the gadget until that member confirms in the portal that they have collected it, or DCW confirms receipt of it. DCW shall inspect and document the condition of the gadget upon receipt against the condition recorded at the time of handover.</li>
<li><strong>Breach of Terms.</strong> Any violation of the terms of this agreement shall entitle DCW to immediately recall the gadget and disqualify you from future equipment loans or associated community privileges.</li>
<li><strong>Data Privacy.</strong> Your personal particulars shall be utilised by DCW solely for the administration and record-keeping of this loan. Your name, email address and Member ID shall not be displayed on publicly accessible gadget pages; the public register may show your verified Wikimedia username as the holder until the gadget is collected on DCW's behalf. Messages exchanged in a return thread are visible only to you, the member collecting the gadget and the DCW team, and are deleted 30 days after the return is closed.</li>
<li><strong>Overdue Recalls and Default.</strong> If DCW recalls the gadget and you have not handed it over, either to DCW or to the member DCW has named to collect it, within 3 days after the return date specified in the recall, a member of the DCW team may record the loan as being in default. DCW will remind you before this happens, though it is not obliged to wait. While a default stands, you may not request, be issued or collect any other DCW gadget. The default is noted on your member profile, which only the DCW team can view. Returning the gadget does not by itself lift a default. A default does not lapse with time; it is lifted by the DCW team after you write to DCW Support and explain what happened. Nothing in this clause limits Clauses 7 and 9.</li>
<li><strong>Acceptance and Record.</strong> By accepting this agreement, you acknowledge that you have read, understood and agreed to abide by all the terms stipulated herein, and confirm that the condition of the gadget and the list of accessories recorded at the time of handover are accurate. Your electronic acceptance shall be logged along with the date, timestamp and version number of this agreement.</li>
</ol>
HTML;
}

/** Text a member accepts before collecting a gadget on DCW's behalf. Trusted HTML. */
function asset_picker_ack_html(): string
{
    return <<<'HTML'
<ul class="ga-agree">
<li>I am collecting this gadget on behalf of DCW, which remains its sole owner. I will not use it, lend it or keep it for myself.</li>
<li>Once I confirm collection, I am responsible for the gadget and its accessories until DCW receives it. I will hand it over to DCW by the date shown.</li>
<li>I will check its condition upon collection and record anything that differs from the handover record.</li>
<li>I will keep what I learn about the other member private and use the message thread only for this handover.</li>
</ul>
HTML;
}
