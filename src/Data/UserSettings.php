<?php

declare(strict_types=1);

namespace App\Data;

use App\Database;
use PDO;

/**
 * General per-user settings — a small, controlled key/value store for structured
 * preferences the app and cron read directly (unlike UserInstructions, which is
 * free text steering the model).
 *
 * Keys are a fixed, self-documenting set (DEFS): adding a new per-user knob is one
 * entry here plus wherever reads it. Every query is hard-scoped to the user id.
 */
final class UserSettings
{
    /**
     * Known settings: key => { default, label, description }. The default is the
     * value used when the user hasn't set one.
     *
     * @var array<string, array{default:string, label:string, description:string}>
     */
    public const DEFS = [
        'work_calendar' => [
            'default'     => WorkLog::WORK_CALENDAR,
            'label'       => 'Work calendar',
            'description' => 'Name of the Google calendar whose events drive work-log tracking and the afternoon "what did you get done?" nudge.',
        ],
        'job_aliases' => [
            'default'     => '',
            'label'       => 'Job full names',
            'description' => 'Expands a short job label to a full name wherever it\'s logged or shown — e.g. '
                . 'your "Arbejde" calendar titles an event just "DSB", but you want work-log entries and replies '
                . 'to say "Danske Statsbaner". One per line, SHORT=Full Name (e.g. "DSB=Danske Statsbaner"). '
                . 'Matched case-insensitively against the job as determined by log_work_time, and applied once '
                . 'at that point — it does not rewrite entries already logged under the short form.',
        ],
        'work_place_groups' => [
            'default'     => '',
            'label'       => 'Workplaces that are one',
            'description' => 'Workplace labels that are the same work at different places (e.g. "DTU", "DTU Risø", "DTU Lyngby" are all DTU). Everywhere — the hours card, balances, '
                . 'summaries, exports — they count as ONE workplace. One group per line, "Group=Place, Place" (e.g. "DTU=DTU Risø, DTU Lyngby"). Set with set_workplace_group.',
        ],
        'cycle_show_fertile' => [
            'default'     => 'off',
            'label'       => 'Show fertile window',
            'description' => 'Whether the cycle card shows the estimated fertile window ("on"/"off"). Off = show only phase and next period.',
        ],
        'theme' => [
            'default'     => 'aurora',
            'label'       => 'Appearance',
            'description' => 'The visual look / colour theme, one of: aurora (the default dark blue), noir '
                . '(dark monochrome with an amber accent), paper (clean light), lavender (soft violet), '
                . 'blush (soft pink), disco (neon on deep purple) — or "auto", which follows the device\'s '
                . 'light/dark setting (and so its day/night schedule) using theme_light by day and theme_dark '
                . 'by night. Changes colours and corner rounding only.',
        ],
        'theme_dark' => [
            'default'     => 'aurora',
            'label'       => 'Dark look (auto)',
            'description' => 'The look used when theme is "auto" and the device is in dark mode: aurora, noir or disco.',
        ],
        'theme_light' => [
            'default'     => 'paper',
            'label'       => 'Light look (auto)',
            'description' => 'The look used when theme is "auto" and the device is in light mode: paper, lavender or blush.',
        ],
        'personality' => [
            'default'     => '2',
            'label'       => 'Assistant personality',
            'description' => 'How much characterful, context-aware personality the assistant\'s replies carry, '
                . 'on a scale of 1–5 (1 = off / plain and neutral; 5 = maximum, leans all the way in). It '
                . 'colours delivery only (e.g. a hyped gym-coach when logging workouts, a mood-matching '
                . 'weather presenter, warm encouragement around cycle tracking) and never changes facts or '
                . 'numbers.',
        ],
        'tax_reserve_pct' => [
            'default'     => '40',
            'label'       => 'Tax reserve %',
            'description' => 'The percentage of business profit (revenue − expenses) to set aside for income '
                . 'tax + AM-bidrag, used for the bookkeeping "reserve" estimate. A rough buffer so the owner '
                . 'does not overspend money that is really SKAT\'s — NOT a filed tax figure. Whole number 0–100 '
                . '(default 40).',
        ],
        'power_supplier_markup' => [
            'default'     => '',
            'label'       => 'Electricity supplier markup (øre/kWh)',
            'description' => 'What your electricity company adds per kWh on top of the spot price, in øre excluding VAT (e.g. 12 or 12,5). It is added to every price and appliance cost, '
                . 'which otherwise are spot + grid tariff + Energinet\'s tariffs + tax, all with 25% VAT. Leave empty for none. Subscriptions and fixed fees are not per-kWh and not included.',
        ],
        'cash_opening' => [
            'default'     => '0',
            'label'       => 'Opening bank balance',
            'description' => 'The bank-account balance BEFORE any tracked movement — the anchor for the cash / '
                . 'expected-balance view. A brand-new business starts at 0; set it if Kachow should reconcile '
                . 'against an account that already had money in it. A number in DKK (default 0).',
        ],
        // Seller/company details for generated private invoices (the "from" block).
        'company_name' => [
            'default'     => '',
            'label'       => 'Company name',
            'description' => 'Your business name, shown as the sender on invoices you generate.',
        ],
        'company_cvr' => [
            'default'     => '',
            'label'       => 'CVR number',
            'description' => 'Your CVR (Danish business registration) number, shown on generated invoices.',
        ],
        'company_address' => [
            'default'     => '',
            'label'       => 'Company address',
            'description' => 'Your business address (street, postcode, city), shown on generated invoices. Use commas or line breaks between lines.',
        ],
        'company_email' => [
            'default'     => '',
            'label'       => 'Company email',
            'description' => 'Contact email shown on generated invoices.',
        ],
        'company_payment' => [
            'default'     => '',
            'label'       => 'Payment details',
            'description' => 'How clients pay you — e.g. "Reg 1234 Konto 5678901", an IBAN, or "MobilePay 12345". Shown on generated invoices.',
        ],
        'home_address' => [
            'default'     => '',
            'label'       => 'Home address',
            'description' => 'Your home address (street, postcode, city). Used as the starting point when the '
                . 'assistant looks up a driving distance, e.g. "log home to Middelfart station". A free-text address.',
        ],
        // Mileage (kørsel): the fixed round-trip distance + the yearly rates (statens
        // takst for business driving, befordringsfradrag for commuting). Rates change
        // yearly — defaults are the 2025 values.
        'mileage_round_trip_km' => [
            'default'     => '0',
            'label'       => 'Round-trip distance (km)',
            'description' => 'Legacy fallback round-trip distance in km, used only when a driving day is logged '
                . 'without a destination. Each mileage destination now carries its own distance — set those on '
                . 'the mileage card instead. A number.',
        ],
        'mileage_rate_high' => [
            'default'     => '3.79',
            'label'       => 'Business rate (first 20,000 km)',
            'description' => 'Statens takst for business driving, first 20,000 km/year, kr/km (2025: 3.79).',
        ],
        'mileage_rate_low' => [
            'default'     => '2.23',
            'label'       => 'Business rate (over 20,000 km)',
            'description' => 'Statens takst for business driving above 20,000 km/year, kr/km (2025: 2.23).',
        ],
        'commute_rate' => [
            'default'     => '2.23',
            'label'       => 'Commuter rate (25–120 km/day)',
            'description' => 'Befordringsfradrag rate for 25–120 km/day, kr/km (2025: 2.23). First 24 km/day are not deductible.',
        ],
        // Voice mode (Gemini Live). Read by the voice endpoints, which clamp the numbers.
        'voice_daily_minutes' => [
            'default'     => '10',
            'label'       => 'Voice minutes per day',
            'description' => 'Voice mode: how many minutes of live voice per day before it stops (default 10, allowed 1–120) — a '
                . 'cost guard. Resets at midnight Copenhagen time.',
        ],
        'voice_idle_seconds' => [
            'default'     => '45',
            'label'       => 'Voice idle timeout (s)',
            'description' => 'Voice mode: the session closes after this many seconds of silence (default 45, allowed 15–300) — '
                . 'so a forgotten session does not keep running. Tap the mic to start again.',
        ],
        'voice_name' => [
            'default'     => 'Puck',
            'label'       => 'Voice',
            'description' => 'Voice mode: the assistant\'s speaking voice, one of Google\'s prebuilt voices (e.g. Puck, Kore, Charon, '
                . 'Fenrir, Aoede, Leda, Orus, Zephyr).',
        ],
        // The cards the app opens on start and pins in its card rail (see HOME_CARD_KEYS). Empty = the app's own default.
        'pinned_quick_actions' => [
            'default'     => '',
            'label'       => 'Pinned shortcuts',
            'description' => 'Suggestions pinned to the start screen (newline-separated, up to 4). Set by pressing and holding a suggestion in the app.',
        ],
        'home_cards' => [
            'default'     => '',
            'label'       => 'Start cards',
            'description' => 'Which cards the app shows on the start screen and keeps one tap away in the card rail (desktop): a comma-separated '
                . 'list, the FIRST one opens at start. Allowed: work_hours (today\'s hours), work_week (last week), work_log, location (today\'s '
                . 'route and places), calendar (this month), cycle, books, moms, cash, pl (profit & loss), mileage, scheduled_tasks, feedback (reports, developer only), recruiter (recruiter links and facts, owner only), dev_ideas (the ideas list), home (lights and thermostats), reminders, lists, weather, places, inbox, timer, train, training_program, progression, loan_pack, power_prices, plug_power, plug_profile, settings, appearance. '
                . 'Empty = the default rail. When the user wants to SET / CHOOSE their start cards, do not ask them to type names: call get_settings with show_card=true and card="home_cards" (a picker card opens, and NOT the personality card).',
        ],
        // Radiator thermostats (Shelly BLU TRV): a name for each valve's id on the gateway.
        'thermostats' => [
            'default'     => '',
            'label'       => 'Thermostats',
            'description' => 'Names for the radiator thermostats, as "name=id" pairs separated by commas, e.g. "Living room=200, Bedroom=201" (the id is '
                . 'the valve\'s id on the Shelly gateway; the first one is 200). Empty = one thermostat, id 200.',
        ],
        'thermostat_rooms' => [
            'default'     => '',
            'label'       => 'Thermostat rooms',
            'description' => 'Which Hue room each thermostat belongs to, so the Home card shows them together: "thermostat name=Hue room name" pairs separated by '
                . 'commas, e.g. "Stue=Living room, Badeværelse=Bathroom". A thermostat with no pair is matched to a Hue room with the same name.',
        ],
        'voice_stop_words' => [
            'default'     => 'farvel, stop tale, hej hej, det var det, tak for nu, goodbye, bye bye, stop talking, that\'s all',
            'label'       => 'Voice stop words',
            'description' => 'Voice mode: words or short phrases that end the conversation (comma separated; Danish and English), e.g. '
                . '"farvel, stop tale, goodbye". Saying one ends the voice session after a short goodbye.',
        ],
        'voice_language' => [
            'default'     => 'auto',
            'label'       => 'Voice language',
            'description' => 'Voice mode language: "en" or "da" — always that language (it also pins the accent, so the voice sounds the same '
                . 'every time). Set by the EN | DA switch in the voice screen; "auto" only means not chosen yet (it then follows the browser '
                . 'language the first time).',
        ],
        'voice_model' => [
            'default'     => 'gemini-3.8-live',
            'label'       => 'Voice model',
            'description' => 'Voice mode: the Gemini Live model id (default gemini-3.8-live). Change only if Google renames it.',
        ],
        // Location tracking (phase 3): how stays are detected from the raw points. Tunable per
        // user after looking at real days; past days are recomputed with the new values.
        'location_stay_radius_m' => [
            'default'     => '100',
            'label'       => 'Stay radius (m)',
            'description' => 'Location tracking: how far (metres) points may spread and still count as ONE stay '
                . '(default 100, allowed 30–500). Larger = fewer, merged stays; smaller = stays split up.',
        ],
        'location_stay_min_minutes' => [
            'default'     => '10',
            'label'       => 'Minimum stay (min)',
            'description' => 'Location tracking: how long (minutes) you must stay somewhere before it counts as a '
                . 'stay (default 10, allowed 3–60). Shorter stops — a red light, driving past — are ignored.',
        ],
        'location_max_accuracy_m' => [
            'default'     => '100',
            'label'       => 'Ignore fixes worse than (m)',
            'description' => 'Location tracking: GPS fixes less accurate than this many metres are ignored for '
                . 'stays, trips and distances (default 100, allowed 20–500).',
        ],
        'location_merge_gap_minutes' => [
            'default'     => '20',
            'label'       => 'Merge gap (min)',
            'description' => 'Location tracking: two stays at the same spot separated by at most this many '
                . 'minutes are merged into one (default 20, allowed 0–120) — smooths over GPS wobble.',
        ],
        'location_max_gap_minutes' => [
            'default'     => '90',
            'label'       => 'Data gap (min)',
            'description' => 'Location tracking: silence longer than this many minutes counts as NO DATA rather '
                . 'than standing still (default 90, allowed 15–1440). Across such a gap no stay is extended, no '
                . 'trip is guessed and nothing is suggested for the kørebog.',
        ],
        'location_silent_alert_hours' => [
            'default'     => '6',
            'label'       => 'Alert if tracking silent for (h)',
            'description' => 'Location tracking: send a push when no position has arrived for this many hours '
                . 'during the day (default 6, allowed 2–48), so a stopped OwnTracks is noticed in hours instead '
                . 'of days. Needs the "Tracking stopped" notification on.',
        ],
        'workclock_min_dwell_minutes' => [
            'default'     => '10',
            'label'       => 'Work clock: min dwell (min)',
            'description' => 'Automatic work clock: a stay at a work place shorter than this is a drive-by and '
                . 'does not count as work (default 10, allowed 3–60). Tuned during the shadow phase.',
        ],
        'work_clock' => [
            'default'     => 'shortcut',
            'label'       => 'Work clock source',
            'description' => 'Work clock: "shortcut" (the stored value for "manual", the default — clock in/out by chat) or '
                . '"location" (the automatic location clock also writes your hours from stays at work places; '
                . 'a day fixed by hand is left alone).',
        ],
        'workclock_max_bridge_hours' => [
            'default'     => '3',
            'label'       => 'Work clock: max bridge (h)',
            'description' => 'Automatic work clock: returning to the SAME workplace later the same day bridges '
                . 'the gap as worked time only if the gap is at most this many hours (default 3, allowed 0–8).',
        ],
        'commute_rate_far' => [
            'default'     => '1.12',
            'label'       => 'Commuter rate (over 120 km/day)',
            'description' => 'Befordringsfradrag rate above 120 km/day, kr/km (2025: 1.12).',
        ],
    ];

    /**
     * Mileage config (distance + rates) as floats.
     *
     * @return array{round_trip:float, rate_high:float, rate_low:float, commute:float, commute_far:float}
     */
    public function mileageConfig(int $userId): array
    {
        $f = fn (string $k): float => (float) ($this->get($userId, $k) ?? '0');

        return [
            'round_trip'  => round($f('mileage_round_trip_km'), 2),
            'rate_high'   => round($f('mileage_rate_high'), 2),
            'rate_low'    => round($f('mileage_rate_low'), 2),
            'commute'     => round($f('commute_rate'), 2),
            'commute_far' => round($f('commute_rate_far'), 2),
        ];
    }

    /**
     * The seller/company profile for generated invoices.
     *
     * @return array{name:string, cvr:string, address:string, email:string, payment:string}
     */
    public function companyProfile(int $userId): array
    {
        return [
            'name'    => (string) ($this->get($userId, 'company_name') ?? ''),
            'cvr'     => (string) ($this->get($userId, 'company_cvr') ?? ''),
            'address' => (string) ($this->get($userId, 'company_address') ?? ''),
            'email'   => (string) ($this->get($userId, 'company_email') ?? ''),
            'payment' => (string) ($this->get($userId, 'company_payment') ?? ''),
        ];
    }

    /** The opening (anchor) bank balance in DKK for the cash view; default 0. */
    public function openingBalance(int $userId): float
    {
        return round((float) ($this->get($userId, 'cash_opening') ?? '0'), 2);
    }

    /** The tax-reserve percentage (0–100) for the reserve estimate; default 40. */
    public function reservePct(int $userId): int
    {
        $v = (int) round((float) ($this->get($userId, 'tax_reserve_pct') ?? '40'));

        return max(0, min(100, $v));
    }

    /** Interprets a stored setting value as a boolean (on/yes/true/1, incl. Danish ja). */
    public static function isTruthy(?string $value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['on', 'yes', 'true', '1', 'ja'], true);
    }

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    public static function exists(string $key): bool
    {
        return isset(self::DEFS[$key]);
    }

    public static function defaultFor(string $key): ?string
    {
        return isset(self::DEFS[$key]) ? (string) self::DEFS[$key]['default'] : null;
    }

    /** Allowed values for the personality dial, in slider order (1 = off … 5 = max). */
    public const PERSONALITY_LEVELS = ['1', '2', '3', '4', '5'];

    /** Available visual themes (the client owns the actual palettes). */
    public const THEMES = ['aurora', 'noir', 'paper', 'lavender', 'blush', 'disco'];

    /** The dark and the light looks. "auto" follows the device and uses one of each. */
    public const DARK_THEMES  = ['aurora', 'noir', 'disco'];
    public const LIGHT_THEMES = ['paper', 'lavender', 'blush'];

    /** Any theme input → a known theme id, or 'auto' (follow the device); unknown → the default 'aurora'. */
    public static function normalizeTheme(?string $value): string
    {
        $v = strtolower(trim((string) $value));
        if (in_array($v, ['auto', 'automatic', 'system', 'device', 'automatisk', 'enhed'], true)) {
            return 'auto';
        }

        return in_array($v, self::THEMES, true) ? $v : 'aurora';
    }

    /** theme_dark / theme_light must be a look of that kind (anything else → that kind's default); theme → normalizeTheme. */
    public static function normalizeThemeFor(string $key, ?string $value): string
    {
        $v = strtolower(trim((string) $value));
        if ($key === 'theme_dark') {
            return in_array($v, self::DARK_THEMES, true) ? $v : 'aurora';
        }
        if ($key === 'theme_light') {
            return in_array($v, self::LIGHT_THEMES, true) ? $v : 'paper';
        }

        return self::normalizeTheme($value);
    }

    /** The renderable "appearance" picker card payload (kind: appearance). */
    public static function appearanceCard(string $theme, ?string $dark = null, ?string $light = null): array
    {
        return [
            'kind'        => 'appearance',
            'theme'       => self::normalizeTheme($theme),
            'theme_dark'  => self::normalizeThemeFor('theme_dark', $dark),
            'theme_light' => self::normalizeThemeFor('theme_light', $light),
        ];
    }

    /** The appearance card for a user, from their three saved settings. */
    public function appearance(int $userId): array
    {
        return self::appearanceCard(
            (string) ($this->get($userId, 'theme') ?? 'aurora'),
            $this->get($userId, 'theme_dark'),
            $this->get($userId, 'theme_light')
        );
    }

    /**
     * Canonicalises any personality input to '1'..'5': accepts a number (clamped) and
     * maps legacy/spoken words (off/neutral → 1, subtle/light → 2, medium → 3, strong → 4,
     * full/max → 5). Unknown → '2'. Keeps old stored values and voice phrases working.
     */
    public static function normalizePersonality(?string $value): string
    {
        $v = strtolower(trim((string) $value));
        $legacy = [
            'off' => '1', 'neutral' => '1', 'none' => '1', 'subtle' => '2', 'light' => '2',
            'medium' => '3', 'moderate' => '3', 'strong' => '4', 'full' => '5', 'max' => '5',
        ];
        if (isset($legacy[$v])) {
            return $legacy[$v];
        }
        if (is_numeric($v)) {
            return (string) max(1, min(5, (int) round((float) $v)));
        }

        return '2';
    }

    /** The Settings card's groups: [id, English label, Danish label, keys]. A setting no group lists lands in "Other", so none can go missing from the card. */
    public const CARD_GROUPS = [
        ['assistant', 'Assistant', 'Assistent', ['personality', 'voice_name', 'voice_language', 'voice_model', 'voice_daily_minutes', 'voice_idle_seconds', 'voice_stop_words']],
        ['company', 'Company & invoices', 'Firma og fakturaer', ['company_name', 'company_cvr', 'company_address', 'company_email', 'company_payment']],
        ['books', 'Bookkeeping', 'Regnskab', ['tax_reserve_pct', 'cash_opening']],
        ['mileage', 'Mileage', 'Kørsel', ['home_address', 'mileage_round_trip_km', 'mileage_rate_high', 'mileage_rate_low', 'commute_rate', 'commute_rate_far']],
        ['work', 'Work', 'Arbejde', ['work_calendar', 'job_aliases', 'work_place_groups', 'work_clock', 'workclock_min_dwell_minutes', 'workclock_max_bridge_hours']],
        ['location', 'Location tracking', 'Positionssporing', ['location_stay_radius_m', 'location_stay_min_minutes', 'location_max_accuracy_m', 'location_merge_gap_minutes', 'location_max_gap_minutes', 'location_silent_alert_hours']],
        ['home', 'Home', 'Hjem', ['thermostats', 'thermostat_rooms', 'power_supplier_markup']],
        ['personal', 'Personal', 'Personligt', ['cycle_show_fertile']],
    ];

    /** Settings that have their own card (Appearance, Start cards): the Settings card links to them instead of listing them. */
    public const CARD_OWN = ['theme', 'theme_dark', 'theme_light', 'home_cards', 'pinned_quick_actions'];

    /** Settings that are long free text (a text area in the card). */
    private const CARD_LONG = ['company_address', 'company_payment', 'job_aliases', 'work_place_groups', 'voice_stop_words', 'thermostats', 'thermostat_rooms'];

    /** Fixed choices: key → [[value, English, Danish], …]. */
    private const CARD_CHOICES = [
        'cycle_show_fertile' => [['off', 'Off', 'Fra'], ['on', 'On', 'Til']],
        'work_clock'         => [['shortcut', 'By chat (manual)', 'Via chat (manuelt)'], ['location', 'Automatic (location)', 'Automatisk (lokation)']],
    ];

    /** "location" or "shortcut" (= manual) from a typed or spoken value, or null if it is neither. */
    public static function normalizeWorkClock(string $value): ?string
    {
        $v = mb_strtolower(trim($value));
        if (in_array($v, ['location', 'gps', 'auto', 'automatic', 'on', 'lokation', 'automatisk'], true)) {
            return 'location';
        }

        return in_array($v, ['shortcut', 'shortcuts', 'ios', 'off', 'manual', 'genvej', 'chat'], true) ? 'shortcut' : null;
    }

    /**
     * The Settings card (kind: settings): every setting with its current value, grouped, with the right kind of field (dial / choice / number / text), so settings are seen and
     * changed in one place instead of only by asking. Appearance and the start cards have their own cards and are linked from the top.
     *
     * @return array<string, mixed>
     */
    public function settingsCard(int $userId): array
    {
        $byKey = [];
        foreach ($this->all($userId) as $row) {
            $byKey[$row['key']] = $row;
        }
        $item = function (string $key) use ($byKey): array {
            $r    = $byKey[$key];
            $type = $key === 'personality' ? 'dial' : (isset(self::CARD_CHOICES[$key]) ? 'choice' : (in_array($key, self::CARD_LONG, true) ? 'textarea' : (is_numeric($r['default']) ? 'number' : 'text')));

            return [
                'key' => $key, 'label' => $r['label'], 'description' => $r['description'], 'value' => $r['value'], 'default' => $r['default'], 'is_custom' => $r['is_custom'], 'type' => $type,
                'choices' => $type === 'choice' ? array_map(static fn (array $c): array => ['value' => $c[0], 'en' => $c[1], 'da' => $c[2]], self::CARD_CHOICES[$key]) : null,
            ];
        };
        $listed = [];
        $groups = [];
        foreach (self::CARD_GROUPS as [$id, $en, $da, $keys]) {
            $keys = array_values(array_filter($keys, static fn (string $k): bool => isset($byKey[$k])));
            $listed = array_merge($listed, $keys);
            if ($keys !== []) {
                $groups[] = ['id' => $id, 'en' => $en, 'da' => $da, 'items' => array_map($item, $keys)];
            }
        }
        $other = array_values(array_filter(array_keys($byKey), static fn (string $k): bool => !in_array($k, $listed, true) && !in_array($k, self::CARD_OWN, true)));
        if ($other !== []) {
            $groups[] = ['id' => 'other', 'en' => 'Other', 'da' => 'Andet', 'items' => array_map($item, $other)];
        }

        return ['kind' => 'settings', 'title' => 'Settings', 'groups' => $groups];
    }

    /** The cards the start screen / rail can show (see the home_cards setting). */
    public const HOME_CARD_KEYS = [
        'work_hours', 'work_week', 'work_log', 'calendar', 'reminders', 'lists', 'weather', 'location', 'places', 'inbox', 'cycle', 'timer',
        'train', 'training_program', 'progression', 'books', 'moms', 'cash', 'pl', 'mileage', 'loan_pack', 'scheduled_tasks', 'home',
        'power_prices', 'plug_power', 'plug_profile', 'settings', 'appearance', 'feedback', 'recruiter', 'dev_ideas',
    ];

    /** The start-cards card: which cards are chosen (in order); the card lets the user pick and order them. @return array<string, mixed> */
    public static function homeCardsCard(string $saved): array
    {
        $chosen = self::normalizeHomeCards($saved);

        return ['kind' => 'home_cards', 'title' => 'Start cards', 'chosen' => $chosen === '' ? [] : explode(',', $chosen), 'options' => self::HOME_CARD_KEYS];
    }

    /**
     * Canonical home_cards: lower-case keys from HOME_CARD_KEYS only, in the order given, no duplicates, comma-separated.
     * Unknown words are dropped.
     */
    public static function normalizeHomeCards(?string $value): string
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', mb_strtolower(trim((string) $value))) ?: [] as $k) {
            $k = str_replace('-', '_', $k);
            if (in_array($k, self::HOME_CARD_KEYS, true) && !in_array($k, $out, true)) {
                $out[] = $k;
            }
        }

        return implode(',', $out);
    }

    /** @return array<int, string> the valid setting keys */
    public static function keys(): array
    {
        return array_keys(self::DEFS);
    }

    /** Current value for a key (stored value, else the default). Null if the key is unknown. */
    public function get(int $userId, string $key): ?string
    {
        if (!self::exists($key)) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT setting_value FROM user_settings WHERE user_id = :u AND setting_key = :k');
        $stmt->execute([':u' => $userId, ':k' => $key]);
        $v = $stmt->fetchColumn();

        return $v === false ? (string) self::DEFS[$key]['default'] : (string) $v;
    }

    /**
     * Sets a known key, owner-scoped. An empty value resets it to the default (deletes
     * the row). Returns false only if the key is unknown.
     */
    public function set(int $userId, string $key, string $value): bool
    {
        if (!self::exists($key)) {
            return false;
        }
        $value = trim($value);
        if ($value === '') {
            return $this->remove($userId, $key);
        }
        $value = mb_substr($value, 0, 255);

        $stmt = $this->db->prepare(
            'INSERT INTO user_settings (user_id, setting_key, setting_value) VALUES (:u, :k, :v)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $stmt->execute([':u' => $userId, ':k' => $key, ':v' => $value]);

        return true;
    }

    /** Resets a key to its default (removes any stored override), owner-scoped. */
    public function remove(int $userId, string $key): bool
    {
        $stmt = $this->db->prepare('DELETE FROM user_settings WHERE user_id = :u AND setting_key = :k');
        $stmt->execute([':u' => $userId, ':k' => $key]);

        return true;
    }

    /**
     * All known settings with the user's current value + default + metadata.
     *
     * @return array<int, array{key:string, label:string, description:string, value:string, default:string, is_custom:bool}>
     */
    public function all(int $userId): array
    {
        $stored = [];
        $stmt = $this->db->prepare('SELECT setting_key, setting_value FROM user_settings WHERE user_id = :u');
        $stmt->execute([':u' => $userId]);
        foreach ($stmt->fetchAll() as $r) {
            $stored[(string) $r['setting_key']] = (string) $r['setting_value'];
        }

        $out = [];
        foreach (self::DEFS as $key => $meta) {
            $out[] = [
                'key'         => $key,
                'label'       => $meta['label'],
                'description' => $meta['description'],
                'value'       => $stored[$key] ?? (string) $meta['default'],
                'default'     => (string) $meta['default'],
                'is_custom'   => isset($stored[$key]),
            ];
        }

        return $out;
    }
}
