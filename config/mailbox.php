<?php

return [

    /*
     * PO BOX CHECK ("Cuadre del buzón"): App\Services\MailboxReconciler and the WhatsApp import.
     *
     * senders: how the PO box appears in an exported chat, its phone number and/or its contact name, separated by commas. The import
     * preview suggests it; the admin always confirms. Kept in the environment, never in code.
     */
    'senders' => array_values(array_filter(array_map('trim', explode(',', (string) env('MAILBOX_SENDERS', ''))))),

    /*
     * near_matches: also offer, as "to confirm", a notice and a label whose numbers differ in exactly one character (about 5% of the
     * labels are misread). Off until it is approved: it goes beyond the matching rules agreed first.
     */
    'near_matches' => (bool) env('MAILBOX_NEAR_MATCHES', false),

];
