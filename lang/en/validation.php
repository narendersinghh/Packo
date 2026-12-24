<?php

// Only what differs from Laravel's own words. The names are the ones people see on the forms.
return [
    'confirmed' => 'The two entries are not the same.',
    'required' => 'Fill in the :attribute.',
    'after' => 'The :attribute must be later than :date.',
    'after_or_equal' => 'The :attribute cannot be before :date.',
    'regex' => 'The :attribute does not look right.',
    'digits' => 'The :attribute must have :digits digits.',
    'date' => 'The :attribute is not a date.',
    'email' => 'The :attribute does not look right.',
    'unique' => 'This :attribute is already in use.',
    'max' => ['string' => 'The :attribute can have :max characters at most.'],
    'attributes' => [
        'alt_phone' => 'other phone', 'due_at' => 'due time', 'due_on' => 'last day', 'starts_at' => 'start', 'ends_at' => 'end', 'next_follow_up_at' => 'next follow-up',
        'move_date_to' => 'last moving date', 'pickup_pincode' => 'pickup PIN code', 'drop_pincode' => 'drop PIN code', 'company_name' => 'company', 'tags.*' => 'tag',
    ],
];
