<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Support\Str;

/** An enquiry form for the company's website. */
class WebForm extends Record
{
    use Audited;

    protected $casts = ['fields' => 'array', 'active' => 'boolean'];

    /** Every question a form may ask, with its usual wording. Name and phone are always asked. */
    public const FIELDS = [
        'name' => 'Your name', 'phone' => 'Phone number', 'email' => 'Email', 'alt_phone' => 'Second phone number', 'company_name' => 'Company name',
        'move_type' => 'What are you moving?', 'home_size' => 'Home size', 'move_date' => 'Moving date',
        'pickup_city' => 'Moving from (city)', 'pickup_address' => 'Pickup address', 'pickup_pincode' => 'Pickup PIN code',
        'drop_city' => 'Moving to (city)', 'drop_address' => 'Drop address', 'drop_pincode' => 'Drop PIN code', 'requirements' => 'Anything else we should know?',
    ];

    protected static function booted(): void
    {
        parent::booted();
        static::creating(fn (self $f) => $f->token ??= Str::random(24));
    }

    public static function starter(): array
    {
        $on = ['name' => true, 'phone' => true, 'pickup_city' => false, 'drop_city' => false, 'move_date' => false, 'home_size' => false, 'requirements' => false];

        return ['name' => 'Website enquiry', 'active' => true, 'title' => 'Get a moving quotation', 'intro' => 'Tell us about your move and we will call you back.', 'button' => 'Send enquiry',
            'thanks' => 'Thank you. We have your enquiry and will call you soon.', 'consent' => null,
            'fields' => array_map(fn ($key, $required) => ['key' => $key, 'label' => self::FIELDS[$key], 'required' => $required], array_keys($on), $on)];
    }
}
