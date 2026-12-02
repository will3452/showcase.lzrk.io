<?php

return [
    'contact_recipient' => env('CONTACT_RECIPIENT', 'williamgalas2@gmail.com'),
    'ticket_lease_seconds' => max(15, (int) env('SHOWCASE_TICKET_LEASE_SECONDS', 120)),
];
