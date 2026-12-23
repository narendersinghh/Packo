<?php

return [
    // Admins and managers must set up two-step login before they can open customer data.
    'require_two_factor' => (bool) env('PACKO_REQUIRE_2FA', true),
];
