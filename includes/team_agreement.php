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
<li><strong>Scope.</strong> All data you see through DCW Engage is confidential, including details of applicants and members, payments, finance records, messages and internal notes.</li>
<li><strong>Purpose.</strong> You will open and use it only as far as your role requires.</li>
<li><strong>No disclosure.</strong> You will not share it outside the authorised team without the written permission of Deoband Community Wikimedia (DCW).</li>
<li><strong>Copies and tools.</strong> You will not download, screenshot or copy it unless your work needs it, and will delete copies afterwards. You will not put it into outside services, including AI tools, that DCW has not approved.</li>
<li><strong>Account security.</strong> You will not share your password or codes, or leave a signed-in device unattended.</li>
<li><strong>Conflicts of interest.</strong> You will not review, approve or pay your own request, and will declare any close connection to an applicant.</li>
<li><strong>Incidents.</strong> You will tell DCW within 2 hours of learning of any loss, leak or unauthorised access.</li>
<li><strong>Leaving.</strong> When your role ends, you will return or delete all data you hold. Confidentiality continues after you leave.</li>
<li><strong>Breach.</strong> DCW may suspend or remove your access, and take further action allowed by DCW's rules.</li>
<li><strong>Acceptance.</strong> Your acceptance is recorded with its date, time and version.</li>
</ol>
HTML;
}
