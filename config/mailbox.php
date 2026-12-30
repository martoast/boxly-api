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

    /*
     * start_at: pickups that closed before this moment are hidden everywhere (screens, counts, alerts); the data stays. Midnight of
     * 2026-12-29 in San Diego. Empty: the whole history shows again.
     */
    'start_at' => env('MAILBOX_START_AT', '2026-12-29T08:00:00Z'),

    /*
     * alert_email: who is told when a pickup does not add up or the PO box goes quiet (boxly:mailbox-alerts). Alex and Erick both read
     * this one. Empty: nobody, the command does nothing.
     */
    'alert_email' => env('MAILBOX_ALERT_EMAIL', 'contact@boxly.mx'),

    /*
     * tell_fewer: the counter gave fewer packages than it announced and says it does not have the others: the team gets the mail, once,
     * even when the notices had no tracking numbers.
     */
    'tell_fewer' => (bool) env('MAILBOX_TELL_FEWER', true),

    /*
     * rails: the guided pickup as the warehouse's start page. "on": everybody; "admins": only admins, to look at it first (the default
     * since the release of 2026-12-29); "off": the screens stay as they are. Turned off with a pickup half done, that one can still be finished.
     */
    'rails' => env('MAILBOX_RAILS', 'admins'),

];
