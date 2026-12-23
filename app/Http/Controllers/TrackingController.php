<?php

namespace App\Http\Controllers;

use App\Models\Claim;
use App\Models\DeliveryProof;
use App\Models\Feedback;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Lr;
use App\Models\Move;
use App\Models\MoveLink;
use App\Models\Payment;
use App\Models\RiskCover;
use App\Services\Automations;
use App\Services\JobClaims;
use App\Services\JobPhotos;
use App\Services\Moving;
use App\Services\Pdf;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The customer's page for one move. It shows only what is listed here: never notes, costs or staff details. */
class TrackingController extends Controller
{
    private function find(string $token): MoveLink
    {
        $link = MoveLink::open($token, 'track');
        if ($link->state() !== 'ok') {
            throw new HttpResponseException(response()->view('public.closed', ['company' => $link->company, 'title' => 'This link has ended', 'text' => 'Please ask the company for a new link.'], 410));
        }

        return $link;
    }

    public function show(Request $request, string $token): View
    {
        $link = $this->find($token);
        $move = $link->move;
        // Staff checking the page should not count as the customer opening it.
        if (! $request->user()) {
            if (! $link->last_opened_at) {
                $move->lead->log('job', "Customer opened the tracking link of {$move->number}");
            }
            $link->opened();
        }
        $lead = $move->lead;
        $settings = Moving::settings();

        return view('public.track', [
            'company' => $link->company, 'token' => $token, 'move' => $move, 'customer' => $lead->name, 'from' => $lead->address('pickup'), 'to' => $lead->address('drop'),
            'money' => $move->status === 'cancelled' ? null : Moving::due($move), 'documents' => $this->documents($link),
            'cover' => RiskCover::where('move_id', $move->id)->where('status', '!=', 'replaced')->latest('id')->first(),
            'claims' => Claim::where('move_id', $move->id)->oldest('id')->get(), 'canClaim' => $this->canClaim($move),
            'feedback' => Feedback::where('move_id', $move->id)->first(), 'reviewUrl' => $settings['review_url'],
        ]);
    }

    /** @return array<int, array{kind: string, id: int, label: string}> */
    private function documents(MoveLink $link): array
    {
        $move = $link->move;
        $rows = [];
        $add = function (string $kind, iterable $records, callable $label) use (&$rows, $link) {
            if (in_array($kind, $link->shares ?? [], true)) {
                foreach ($records as $r) {
                    $rows[] = ['kind' => $kind, 'id' => $r->id, 'label' => $label($r)];
                }
            }
        };
        $add('quotation', $move->quotation ? [$move->quotation] : [], fn ($q) => 'Quotation '.$q->label());
        $add('risk', $this->records('risk', $move)->get(), fn ($c) => $c->kind === 'fov' ? 'Carrier\'s risk declaration' : 'Insurance declaration');
        $add('packing', $move->packingItems()->exists() ? [$move] : [], fn () => 'Packing list');
        $add('lr', $this->records('lr', $move)->get(), fn ($l) => 'LR '.$l->number);
        $add('invoice', $this->records('invoice', $move)->get(), fn ($i) => ($i->type === 'credit_note' ? 'Credit note ' : 'Invoice ').$i->number);
        $add('receipt', $this->records('receipt', $move)->get(), fn ($p) => ($p->kind === 'refund' ? 'Refund ' : 'Receipt ').$p->number);
        $add('proof', $this->records('proof', $move)->get(), fn () => 'Delivery proof');

        return $rows;
    }

    /** What this customer may open, limited to this one job. */
    private function records(string $kind, Move $move)
    {
        return match ($kind) {
            'quotation' => $move->quotation(),
            'packing' => Move::whereKey($move->id),
            'lr' => Lr::where('move_id', $move->id),
            'invoice' => Invoice::where('status', 'issued')->where(fn ($q) => $q->where('move_id', $move->id)->when($move->quotation_id, fn ($q, $id) => $q->orWhere('quotation_id', $id))),
            // An advance can arrive before the job exists.
            'receipt' => Payment::where('lead_id', $move->lead_id)->whereNull('voided_at')->where(fn ($q) => $q->where('move_id', $move->id)->orWhereNull('move_id')),
            'risk' => RiskCover::where('move_id', $move->id)->whereIn('status', ['waiting', 'accepted']),
            'proof' => DeliveryProof::where('move_id', $move->id),
            default => abort(404),
        };
    }

    public function document(string $token, string $kind, int $id): Response
    {
        $link = $this->find($token);
        abort_unless(in_array($kind, $link->shares ?? [], true), 404);
        $record = $this->records($kind, $link->move)->findOrFail($id);

        return match ($kind) {
            'quotation' => QuotationController::render($record),
            'packing' => Pdf::response('pdf.packing', ['job' => $record->load('packingItems', 'lead'), 'title' => 'Packing list '.$record->number]),
            'lr' => Pdf::response('pdf.lr', ['lr' => $record, 'title' => 'LR '.$record->number]),
            'invoice' => Pdf::response('pdf.invoice', ['doc' => $record->load(['lines', 'original', 'move']), 'title' => ($record->type === 'credit_note' ? 'Credit note ' : 'Invoice ').$record->number]),
            'receipt' => Pdf::response('pdf.receipt', ['payment' => $record->load('allocations.invoice', 'lead'), 'title' => ($record->kind === 'refund' ? 'Refund ' : 'Receipt ').$record->number]),
            'risk' => RiskController::render($record),
            'proof' => ProofController::render($record),
        };
    }

    public function risk(Request $request, string $token): RedirectResponse
    {
        $link = $this->find($token);
        $data = $request->validate(['answer' => ['required', Rule::in(['accept', 'decline'])], 'name' => 'required|string|min:2|max:100', 'agree' => 'accepted_if:answer,accept', 'seen' => 'required|string|max:40'],
            ['name.*' => 'Please type your full name.', 'agree.*' => 'Please tick the box to accept.']);
        DB::transaction(function () use ($link, $data, $request) {
            $cover = RiskCover::where(['move_id' => $link->move_id, 'status' => 'waiting'])->latest('id')->lockForUpdate()->first();
            if (! $cover || $cover->fingerprint() !== $data['seen']) {
                throw ValidationException::withMessages(['seen' => 'The company changed this declaration. Please check it again.']);
            }
            $yes = $data['answer'] === 'accept';
            $cover->update(['status' => $yes ? 'accepted' : 'declined', 'decided_by' => $data['name'], 'decided_at' => now(), 'decided_how' => 'link', 'decided_ip' => $request->ip()]);
            $link->move->lead->log('job', $cover->kindName().' for '.$link->move->number.($yes ? ' accepted by ' : ' declined by ').$data['name']);
        });

        return redirect()->route('track', $token);
    }

    /** From the moment the goods are on the truck until some days after delivery. */
    private function canClaim(Move $move): bool
    {
        return in_array($move->status, ['loaded', 'in_transit'], true)
            || (in_array($move->status, ['delivered', 'closed'], true) && $move->delivered_at?->copy()->addDays((int) Moving::settings()['claim_days'])->endOfDay()->isFuture());
    }

    public function claim(Request $request, string $token): RedirectResponse
    {
        $link = $this->find($token);
        abort_unless($this->canClaim($link->move), 409);
        // The form has five fixed rows; the empty ones are left out. People type rupees.
        $rows = array_filter((array) $request->input('items'), fn ($i) => is_array($i) && filled($i['name'] ?? null));
        $request->merge(['items' => array_values(array_map(fn ($i) => [...$i, 'paise' => is_numeric($i['rupees'] ?? null) ? (int) round($i['rupees'] * 100) : (blank($i['rupees'] ?? null) ? 0 : 'x')], $rows))]);
        $data = $request->validate([...JobClaims::rules(), 'name' => 'required|string|min:2|max:100', 'key' => 'required|string|max:40', 'photos' => 'array|max:6', 'photos.*' => JobPhotos::RULE],
            JobClaims::MESSAGES + ['name.*' => 'Please type your full name.', 'photos.*' => 'Add up to 6 photos in JPG or PNG format.']);
        abort_if(Claim::where(['move_id' => $link->move_id, 'source' => 'customer'])->where('created_at', '>', now()->subDay())->count() >= 10, 429);
        $claim = JobClaims::report($link->move, $data, 'customer', $data['name'], $data['key']);
        foreach ($data['photos'] ?? [] as $n => $photo) {
            JobPhotos::add($link->move, $photo, ['claim_id' => $claim->id, 'stage' => 'damage', 'source' => 'customer'], substr($data['key'], 0, 37)."-{$n}");
        }

        return redirect()->to(route('track', $token).'#claims')->with('told', "Your report {$claim->number} has reached the company.");
    }

    public function feedback(Request $request, string $token): RedirectResponse
    {
        $link = $this->find($token);
        $move = $link->move;
        abort_unless(in_array($move->status, ['delivered', 'closed'], true), 409);
        $data = $request->validate(['rating' => 'required|integer|between:1,5', 'comment' => 'nullable|string|max:2000'], ['rating.*' => 'Please choose 1 to 5.']);
        try {
            DB::transaction(function () use ($move, $data, $request) {
                Feedback::create([...$data, 'lead_id' => $move->lead_id, 'move_id' => $move->id, 'ip' => $request->ip()]);
                $move->lead->log('job', "Customer rated {$move->number} {$data['rating']} of 5".(filled($data['comment'] ?? null) ? ': '.$data['comment'] : ''));
                if ($data['rating'] <= 3) {
                    Moving::askManager($move->lead, "Call {$move->lead->name}: rated the move {$data['rating']} of 5", $data['comment'] ?? null);
                }
            });
        } catch (UniqueConstraintViolationException) {
            return redirect()->to(route('track', $token).'#feedback');
        }
        Automations::fire('feedback', $move->lead, ['move_id' => $move->id, 'job' => $move->number, 'rating' => (int) $data['rating']]);

        return redirect()->to(route('track', $token).'#feedback');
    }
}
