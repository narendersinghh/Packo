<?php

namespace App\Slots\Job;

use App\Models\DeliveryProof;
use App\Models\JobPhoto;
use App\Models\Move;

class Delivery
{
    public static function data(Move $move): ?array
    {
        $proof = DeliveryProof::where('move_id', $move->id)->first();

        return ['proof' => $proof ? $proof->only('id', 'receiver_name', 'place', 'remarks', 'signed_at', 'taken_by') + ['relation' => DeliveryProof::RELATIONS[$proof->relation], 'paper' => ! $proof->signature_path,
            'missing' => collect($proof->packages)->where('delivered', false)->count(), 'packages' => count($proof->packages ?? [])] : null,
            'relations' => DeliveryProof::RELATIONS, 'photos' => JobPhoto::where('move_id', $move->id)->where('stage', '!=', 'damage')->oldest('id')->get(['id', 'stage', 'source', 'note', 'delivery_proof_id', 'created_at'])];
    }
}
