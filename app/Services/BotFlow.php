<?php

namespace App\Services;

/**
 * The rules of bot flows, without the database and without sending anything. The live chat and the test chat both use this.
 * A flow is a list of steps; the first one is the start. Each step has an id and says which step comes next.
 */
class BotFlow
{
    public const TYPES = ['message', 'question', 'branch', 'tag', 'assign', 'person', 'wait', 'end'];

    public const TESTS = ['filled', 'empty', 'is', 'contains'];

    /** A chat that passes this many steps is stopped, whatever the flow says. */
    public const MOST_STEPS = 150;

    /** How often a question is asked again when the answer does not fit. */
    private const TRIES = 2;

    public static function start(array $steps): array
    {
        return ['step' => $steps[0]['id'] ?? null, 'waiting' => null, 'tries' => 0, 'count' => 0, 'answer' => null];
    }

    /** Steps that this step can lead to. @return array<string, ?string> what the link is called => step id */
    public static function links(array $step): array
    {
        return match ($step['type']) {
            'person', 'end' => [],
            'branch' => ['When it is true' => $step['yes'] ?? null, 'When it is not' => $step['no'] ?? null],
            'question' => ! empty($step['buttons']) ? array_combine(array_map(fn ($i, $b) => 'Button '.($i + 1), array_keys($step['buttons']), $step['buttons']), array_map(fn ($b) => $b['next'] ?? null, $step['buttons'])) : ['Then' => $step['next'] ?? null],
            default => ['Then' => $step['next'] ?? null],
        };
    }

    /** Everything that would leave a customer stuck, in plain words. @return array<int, array{step: ?string, text: string}> */
    public static function problems(array $steps): array
    {
        if (! $steps) {
            return [['step' => null, 'text' => 'Add a first step.']];
        }
        $by = array_column($steps, null, 'id');
        $place = array_flip(array_column($steps, 'id'));
        $say = fn (string $id, string $text) => ['step' => $id, 'text' => 'Step '.($place[$id] + 1).': '.$text];
        $out = [];
        $next = $open = [];
        foreach ($steps as $s) {
            $id = $s['id'];
            $next[$id] = [];
            if ($missing = self::missing($s)) {
                $out[] = $say($id, $missing);
            }
            foreach (self::links($s) as $name => $to) {
                if (isset($by[$to ?? ''])) {
                    $next[$id][] = $to;
                } else {
                    $out[] = $say($id, "choose the step for \"{$name}\". The chat would stop here.");
                    $open[] = $id;
                }
            }
        }
        // Which steps can be reached from the start.
        $seen = self::reach([$steps[0]['id']], $next);
        foreach ($steps as $s) {
            if (! isset($seen[$s['id']])) {
                $out[] = $say($s['id'], 'no other step leads here, so it is never used. Link to it or remove it.');
            }
        }
        // Going round without ever asking the customer something would send messages forever.
        $silent = array_map(fn ($id) => $by[$id]['type'] === 'question' ? [] : $next[$id], array_combine(array_keys($next), array_keys($next)));
        $rounds = array_filter(array_keys($silent), fn ($id) => isset(self::reach($silent[$id], $silent)[$id]));
        if ($rounds) {
            $out[] = $say(reset($rounds), 'goes round in a circle without waiting for an answer: steps '.implode(', ', array_map(fn ($id) => $place[$id] + 1, $rounds)).'. Put a question in the circle or lead one step out of it.');
        }
        // From every step there must be some way to an end or a person. A link that is still open was already named above.
        $back = array_fill_keys(array_keys($next), []);
        foreach ($next as $from => $tos) {
            foreach ($tos as $to) {
                $back[$to][] = $from;
            }
        }
        $leaves = self::reach([...$open, ...array_filter(array_keys($next), fn ($id) => in_array($by[$id]['type'], ['person', 'end'], true))], $back);
        foreach (array_keys($seen) as $id) {
            if (! isset($leaves[$id]) && $next[$id] && ! in_array($id, $rounds, true)) {
                $out[] = $say($id, 'has no way to an end or to a person. The customer could never leave the bot.');
                break;
            }
        }

        return $out;
    }

    /** What still has to be filled in on this step. */
    private static function missing(array $s): ?string
    {
        $empty = fn ($v) => trim((string) $v) === '';
        $labels = array_map(fn ($b) => mb_strtolower(trim((string) ($b['label'] ?? ''))), $s['buttons'] ?? []);

        return match (true) {
            in_array($s['type'], ['message', 'question'], true) && $empty($s['text'] ?? '') => 'write the text.',
            $s['type'] === 'question' && in_array('', $labels, true) => 'every button needs a word on it.',
            $s['type'] === 'question' && count($labels) !== count(array_unique($labels)) => 'two buttons have the same word.',
            $s['type'] === 'tag' && $empty($s['tag'] ?? '') => 'write the tag.',
            $s['type'] === 'wait' && ! ($s['minutes'] ?? 0) => 'enter the minutes.',
            $s['type'] === 'branch' && in_array($s['test'] ?? '', ['is', 'contains'], true) && $empty($s['value'] ?? '') => 'write the value to look for.',
            default => null,
        };
    }

    private static function reach(array $from, array $next): array
    {
        $seen = [];
        while ($from) {
            $id = array_pop($from);
            if (! isset($seen[$id])) {
                $seen[$id] = true;
                array_push($from, ...$next[$id] ?? []);
            }
        }

        return $seen;
    }

    /**
     * Do one step. While 'waiting' is "answer", pass what the customer wrote; while it is "time", call this when the time is over.
     *
     * @param array $known lead fields by name, for branches and for {name}
     * @return array{0: array, 1: array} the new state, and what to do: ['do' => say|save|tag|assign|person|end|wait, ...]
     */
    public static function step(array $steps, array $state, array $known = [], ?string $answer = null): array
    {
        $step = array_column($steps, null, 'id')[$state['step'] ?? ''] ?? null;
        if (! $step || ++$state['count'] > self::MOST_STEPS) {
            return [[...$state, 'waiting' => 'over'], [['do' => 'person', 'reason' => 'stuck']]];
        }
        $go = fn (?string $to, array $more = []) => [...$state, 'step' => $to, 'waiting' => null, 'tries' => 0, ...$more];
        $text = strtr($step['text'] ?? '', ['{name}' => (string) ($known['name'] ?? ''), '{company}' => (string) ($known['company'] ?? '')]);

        switch ($step['type']) {
            case 'message':
                return [$go($step['next']), [['do' => 'say', 'text' => $text, 'buttons' => []]]];
            case 'question':
                $buttons = $step['buttons'] ?? [];
                if (($state['waiting'] ?? null) !== 'answer') {
                    return [[...$state, 'waiting' => 'answer'], [['do' => 'say', 'text' => $text, 'buttons' => array_column($buttons, 'label')]]];
                }
                $said = trim((string) $answer);
                $value = $said;
                $to = $step['next'] ?? null;
                $fits = $said !== '';
                if ($buttons) {
                    $fits = false;
                    foreach ($buttons as $i => $b) {
                        if ($said === (string) ($i + 1) || mb_strtolower($said) === mb_strtolower(trim($b['label']))) {
                            [$fits, $value, $to] = [true, $b['label'], $b['next']];
                            break;
                        }
                    }
                }
                $field = $step['field'] ?? null;
                if ($fits && $field) {
                    $value = LeadDetails::clean($field, $value);
                    // A button is the company's own wording, so it moves on even when it does not fit the field.
                    $fits = $value !== null || (bool) $buttons;
                }
                if (! $fits) {
                    if ($state['tries'] >= self::TRIES) {
                        return [$go($step['id'], ['waiting' => 'over']), [['do' => 'person', 'reason' => 'not_understood']]];
                    }

                    return [[...$state, 'tries' => $state['tries'] + 1], [['do' => 'say', 'text' => 'Sorry, I did not understand that. '.$text, 'buttons' => array_column($buttons, 'label')]]];
                }

                return [$go($to, ['answer' => $said]), $field && $value !== null ? [['do' => 'save', 'field' => $field, 'value' => $value]] : []];
            case 'branch':
                $has = trim(LeadDetails::show(($step['field'] ?? '') === 'answer' ? ($state['answer'] ?? '') : ($known[$step['field'] ?? ''] ?? '')));
                $want = trim((string) ($step['value'] ?? ''));
                $yes = match ($step['test'] ?? 'filled') {
                    'empty' => $has === '', 'is' => mb_strtolower($has) === mb_strtolower($want),
                    'contains' => $want !== '' && mb_stripos($has, $want) !== false, default => $has !== '',
                };

                return [$go($yes ? $step['yes'] : $step['no']), []];
            case 'tag':
                return [$go($step['next']), [['do' => 'tag', 'tag' => $step['tag']]]];
            case 'assign':
                return [$go($step['next']), [['do' => 'assign', 'user' => $step['user'] ?? null]]];
            case 'wait':
                return ($state['waiting'] ?? null) === 'time' ? [$go($step['next']), []] : [[...$state, 'waiting' => 'time'], [['do' => 'wait', 'minutes' => (int) $step['minutes']]]];
            default:
                return [[...$state, 'waiting' => 'over'], [...($text !== '' ? [['do' => 'say', 'text' => $text, 'buttons' => []]] : []), ['do' => $step['type'], 'reason' => $step['type'] === 'person' ? 'flow' : 'finished']]];
        }
    }
}
