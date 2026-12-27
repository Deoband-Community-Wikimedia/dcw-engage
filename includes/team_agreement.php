<?php
/**
 * DCW Engage - the confidentiality agreement every team account accepts before using the workspace.
 * Raise the version when the text changes: everyone is then asked to accept again.
 */
const TEAM_AGREEMENT_VERSION = 1;

/** Trusted HTML (no user input in it). */
function team_agreement_html(): string
{
    return <<<'HTML'
<ol>
<li><strong>Scope.</strong> All information accessed through DCW Engage is confidential, including applicant and member details, payments, financial records, messages and internal notes.</li>
<li><strong>Purpose.</strong> You must access and use it only to the extent your role requires.</li>
<li><strong>No disclosure.</strong> You must not share it outside the authorised team without prior written permission from Deoband Community Wikimedia (DCW).</li>
<li><strong>Copies and tools.</strong> You must not download, screenshot or copy it unless required for your work, and must delete copies afterwards. You must not submit it to external services, including AI tools, that DCW has not approved.</li>
<li><strong>Account security.</strong> You must not share your password or verification codes, or leave a signed-in device unattended.</li>
<li><strong>Conflicts of interest.</strong> You must not review, approve or disburse your own request, and must declare any close connection to an applicant.</li>
<li><strong>Incidents.</strong> You must report any loss, leak or unauthorised access to DCW within 2 hours of becoming aware of it.</li>
<li><strong>Leaving.</strong> When your role ends, you must return or delete all data in your possession. Confidentiality continues after you step down.</li>
<li><strong>Breach.</strong> DCW may suspend or revoke your access, and take further action permitted under DCW's rules.</li>
<li><strong>Acceptance.</strong> Your acceptance is recorded along with the date, time and version.</li>
</ol>
HTML;
}
