<?php

declare(strict_types=1);

namespace App\Tools;

use App\Data\Mileage;
use App\Data\MileageSuggestions;

/**
 * Tool: show the mileage (kørsel) card — this year's business driving deduction, the
 * separate commuter befordringsfradrag estimate, and the 60-day counter.
 */
final class GetMileage implements Tool
{
    public function __construct(private Mileage $mileage, private MileageSuggestions $suggest, private ?\App\Data\OwnerDraws $draws = null)
    {
    }

    public function name(): string
    {
        return 'get_mileage';
    }

    public function description(): string
    {
        return 'Shows driving / mileage (kørsel): this year\'s business driving deduction (statens takst, the '
            . 'first 60 days at your customer) and, separately, the commuter befordringsfradrag estimate for '
            . 'day 61+, with a "X of 60 business days used" counter. Use for "show my mileage", "how much '
            . 'driving deduction do I have", "kørselsfradrag", "min kørsel", "how many driving days left". '
            . 'Business driving lowers your profit + tax reserve; the commuter part is a personal-return figure. '
            . 'The result also lists the most recent logged `trips` (id, date, destination, counted_as, km) — '
            . 'use them to answer "what did I log" and to find the id for update_trip / delete_trip when the '
            . 'user says a trip is wrong or doubled. `mileage_money_drawn` / `mileage_money_left` = what the owner has already drawn for the year\'s driving and what is still to draw (register a draw with add_owner_draw kind mileage).  It may also list `suggestions`: drives detected from '
            . 'location that aren\'t logged yet — if there are any, mention them and offer to open mileage so '
            . 'the user can confirm each one on the card.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => [], 'required' => []];
    }

    public function execute(array $arguments, int $userId): array
    {
        $card = $this->suggest->attach($this->mileage->card($userId, 0), $userId);
        // Kørepenge drawn for this year's periods (add_owner_draw kind mileage) and what is still owed; null = the migration is not run yet.
        $year  = (string) ($card['year'] ?? date('Y'));
        $drawn = $this->draws?->mileagePaid($userId, $year . '-01-01', $year . '-12-31');

        return [
            'suggestions'        => array_map(static fn (array $s): array => [
                'date'        => $s['date'],
                'route'       => $s['route'],
                'km'          => $s['km'],
                'destination' => $s['destination'],
                'needs_link'  => $s['needs_link'],
            ], $card['suggestions'] ?? []),
            'business_deduction' => $card['business']['amount'],
            'business_days'      => $card['business']['days'],
            'mileage_money_drawn' => $drawn,
            'mileage_money_left' => $drawn === null ? null : round(max(0.0, (float) $card['business']['amount'] - $drawn), 2),
            'commuter_estimate'  => $card['commuter']['amount'],
            'destinations'       => array_map(static fn (array $d): array => [
                'name'          => $d['name'],
                'type'          => $d['type'],
                'days_remaining' => $d['counter']['remaining'] ?? null,
                'commuting_now' => $d['counter']['commuting_now'] ?? null,
            ], $card['destinations']),
            'trips'              => Mileage::tripsForModel($card),
            '_render'            => $card,
        ];
    }
}
