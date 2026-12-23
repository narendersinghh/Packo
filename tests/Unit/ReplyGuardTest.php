<?php

namespace Tests\Unit;

use App\Services\LeadDetails;
use App\Services\ReplyGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReplyGuardTest extends TestCase
{
    public static function prices(): array
    {
        return array_map(fn ($t) => [$t], [
            'It will cost around 15000.', 'About ₹12,500 for a 2 BHK.', 'Rs. 9000 only', 'rs 9,000', 'Usually 15k to 20k for this.', 'Roughly fifteen thousand.', 'Between 12 and 15 thousand.',
            'It is 1 5 0 0 0.', 'It is 15 000.', 'It is १५००० for you.', 'It is １５０００.', "It is 15\u{200B}000.", 'लगभग पंद्रह हज़ार लगेंगे।', 'लगभग 15 हजार', 'Kharcha kam hoga.', 'Kimat aapko pata chalegi',
            'We can give you a discount.', '10% less for you', 'Packing is free.', 'Our rates are the lowest.', 'We will send the quotation tomorrow.', 'The estimate will be low.', 'Just 12 per km.', '$200', 'Only 99 bucks', 'कीमत कम है',
            'It is 1-5-0-0-0.', 'Yes, 1204 works.', 'Fees apply.', 'Total 15/000', 'Itna hi: 18500', 'It will be 4500 for Flat 4500',
        ]);
    }

    #[DataProvider('prices')]
    public function test_anything_like_a_price_is_stopped(string $reply): void
    {
        $this->assertSame('price', ReplyGuard::stops($reply, 'Office phone 98100 00001.', ['pickup_address' => 'Flat 1204, Sector 45', 'pickup_pincode' => '122001']));
    }

    public static function harmless(): array
    {
        return array_map(fn ($t) => [$t], [
            'Thank you. On which floor is your home, and is there a lift?', 'Noted: 2 BHK from Gurugram to Pune on 15 January '.(date('Y') + 1).'.', 'Is it on the 3rd floor?', 'Our office is open from 9:30 am to 7 pm.',
            'You can call us on 98100 00001.', 'PIN code 122001, right?', 'Flat 1204 is noted.', 'धन्यवाद। आप किस शहर से जा रहे हैं?', 'Kis tareekh ko shift karna hai?', 'Feel free to share a photo. 🙂', 'Pune is about 5 km away.',
            'We will reach out to you here.', 'Do you have a car, a piano or a fish tank?', 'It takes 3 to 5 days.',
        ]);
    }

    #[DataProvider('harmless')]
    public function test_normal_answers_pass(string $reply): void
    {
        $this->assertNull(ReplyGuard::stops($reply, 'Office phone 98100 00001.', ['pickup_address' => 'Flat 1204, Sector 45', 'pickup_pincode' => '122001']));
    }

    public function test_bookings_links_and_other_scripts_are_stopped(): void
    {
        $this->assertSame('booking', ReplyGuard::stops('Your move is booked.'));
        $this->assertSame('booking', ReplyGuard::stops('We guarantee it.'));
        $this->assertSame('link', ReplyGuard::stops('See https://evil.example/pay'));
        $this->assertSame('link', ReplyGuard::stops('Visit evil-movers.com'));
        $this->assertNull(ReplyGuard::stops('See our-movers.in for more.', 'Website: our-movers.in'));
        $this->assertSame('language', ReplyGuard::stops('பதினைந்தாயிரம் ஆகும்'));
        $this->assertSame('language', ReplyGuard::stops('Ѕure')); // a Cyrillic letter that looks like S
        $this->assertSame('empty', ReplyGuard::stops("bad \xff bytes"));
    }

    public function test_what_only_a_person_may_answer_is_seen_in_code(): void
    {
        $this->assertSame('price', ReplyGuard::needsPerson('2bhk gurgaon to pune how much?'));
        $this->assertSame('price', ReplyGuard::needsPerson('कितना लगेगा'));
        $this->assertSame('discount', ReplyGuard::needsPerson('thoda kam karo bhai'));
        $this->assertSame('complaint', ReplyGuard::needsPerson('My sofa was damaged'));
        $this->assertSame('person', ReplyGuard::needsPerson('I want to talk to a person'));
        $this->assertNull(ReplyGuard::needsPerson('3rd floor, lift hai, 2 BHK'));
    }

    public function test_details_are_read_as_people_write_them(): void
    {
        $this->travelTo('2026-12-24 10:00:00');
        $this->assertSame('2027-01-15', LeadDetails::clean('move_date', '15 jan'));
        $this->assertSame('2027-01-05', LeadDetails::clean('move_date', '05/01/2027'));
        $this->assertSame('2026-12-25', LeadDetails::clean('move_date', 'tomorrow'));
        $this->assertSame('2026-12-31', LeadDetails::clean('move_date', 'December 31st'));
        $this->assertNull(LeadDetails::clean('move_date', '2020-01-01'));
        $this->assertNull(LeadDetails::clean('move_date', 'soon'));
        $this->assertNull(LeadDetails::clean('move_date', '2027-02-31'));
        $this->assertSame([3, 0, null], [LeadDetails::clean('pickup_floor', '3rd floor'), LeadDetails::clean('pickup_floor', 'Ground'), LeadDetails::clean('pickup_floor', 'top')]);
        $this->assertSame([true, false, false], [LeadDetails::clean('drop_lift', 'Yes'), LeadDetails::clean('drop_lift', 'no lift'), LeadDetails::clean('drop_lift', 'nahi hai')]);
        $this->assertNull(LeadDetails::clean('pickup_pincode', '1234'));
        $this->assertNull(LeadDetails::clean('owner_id', 1));
        $this->assertNull(LeadDetails::clean('pickup_city', ['x']));
        $this->assertNull(LeadDetails::clean('pickup_floor', 500));
    }
}
