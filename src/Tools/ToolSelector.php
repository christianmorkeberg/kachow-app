<?php

declare(strict_types=1);

namespace App\Tools;

/**
 * Chooses a relevant subset of tool declarations for a given user message, so we
 * don't send all ~24 tools on every request (Google's guidance is 10–20; a big
 * flat list hurts selection accuracy and costs tokens).
 *
 * Strategy: deterministic keyword routing by domain group. Matched groups are
 * sent; if NOTHING matches (ambiguous message, e.g. "delete that one"), fall back
 * to ALL tools. This only ever narrows when confident — extra tools (false
 * positives) are harmless; dropping a needed tool (false negative) is what we
 * avoid, so the fallback is deliberately generous.
 *
 * Cross-user read tools live in their domain group, so a question about a
 * connection's data ("how much did Alex squat?") pulls them in via the domain.
 */
final class ToolSelector
{
    /**
     * Tools offered on EVERY request, even when the message narrows to one domain,
     * so the assistant can proactively capture a personal fact in any conversation, and
     * chart whatever domain's data the turn fetched (show_chart).
     */
    private const ALWAYS = ['remember_about_me', 'show_chart'];

    /**
     * Groups sent when NOTHING matched (a keyword-less / ambiguous turn). Bounding the
     * fallback to the everyday domains keeps that request small instead of shipping all
     * ~90 tools (a big, slow payload). The rarer/admin domains (wishlist, vinyls,
     * connections, admin, devideas, settings, feedback) all have distinctive keywords,
     * so a genuine request for them matches its group and never relies on the fallback.
     */
    private const CORE_FALLBACK = [
        'workouts', 'shopping', 'calendar', 'weather', 'worktime', 'worklog',
        'receipts', 'email', 'cycle', 'reminders', 'memory', 'instructions', 'profile',
        // A novel meta phrasing that matches no group still gets the capability-reference tool.
        'help',
    ];

    /** group => tool names */
    private const GROUPS = [
        'workouts' => [
            'log_workout', 'get_workout_history', 'get_workout_progress', 'merge_exercises',
            'update_workout', 'delete_workout',
            'get_connected_workouts', 'get_connected_workout_progress', 'get_connected_workout_plan',
            'log_connected_workout', 'training_load',
            'create_workout_plan', 'get_workout_plan', 'get_week_plan', 'check_off_exercise',
            'uncheck_exercise', 'add_plan_exercise', 'remove_plan_exercise', 'delete_workout_plan',
            'save_training_program', 'add_program_days', 'get_training_program', 'update_training_program', 'remove_program_days', 'delete_training_program', 'share_training_program',
            'find_program_in_memory', 'get_about_me', 'forget_about_me', 'forget_instruction', 'open_workout_timer',
        ],
        'wishlist' => [
            'add_wishlist_item', 'get_wishlist', 'update_wishlist_item', 'delete_wishlist_item',
            'get_connected_wishlist',
        ],
        'shopping' => [
            'list_shopping_lists', 'get_shopping_list', 'add_to_shopping_list', 'check_off_item',
            'uncheck_item', 'remove_from_shopping_list', 'clear_checked_items', 'delete_shopping_list', 'rename_shopping_list',
            'set_list_grouping',
        ],
        'home' => [
            'home_device_call', 'get_home_agent_setup', 'refresh_home_devices', 'set_thermostat', 'get_thermostats', 'get_thermostat_probe', 'get_gateway_script', 'hue_color', 'show_home',
        ],
        'calendar' => [
            'get_calendar_events', 'get_calendar_month', 'insert_calendar_event', 'update_calendar_event', 'delete_calendar_event',
            'list_calendars', 'get_connected_calendar',
        ],
        'instructions' => [
            'remember_instruction', 'get_instructions', 'forget_instruction',
        ],
        'profile' => [
            'set_my_name',
        ],
        'memory' => [
            'remember_about_me', 'get_about_me', 'update_about_me', 'forget_about_me',
        ],
        'connections' => [
            'send_connection_request', 'list_connections', 'accept_connection_request',
            'remove_connection', 'update_connection_sharing',
        ],
        'admin' => [
            'create_invite',
        ],
        'vinyls' => [
            'add_vinyl', 'get_vinyls', 'rate_vinyl', 'update_vinyl', 'remove_vinyl',
            'recommend_vinyl', 'assess_vinyl', 'get_connected_vinyls',
        ],
        // Electricity price per kWh (spot + tariffs), cheapest hours for the dishwasher / washer.
        'power' => [
            'get_power_prices', 'get_plug_power', 'get_plug_profile', 'name_plug', 'set_plug', 'name_programme', 'label_run', 'notify_when_done', 'get_plug_script',
        ],
        // The full-screen wall display: its sign-in link.
        'kiosk' => [
            'get_kiosk_setup',
        ],
        'weather' => [
            'get_current_weather', 'get_weather_forecast',
        ],
        'worktime' => [
            'get_work_hours', 'get_work_summary', 'log_work_event', 'delete_work_event', 'update_work_session', 'get_change_log', 'restore_change', 'set_work_schedule', 'set_workplace_group', 'get_work_balance', 'add_work_absence', 'delete_work_absence', 'suggest_work_holidays',
            'get_connected_work_hours',
        ],
        'worklog' => [
            'log_work_time', 'get_work_log', 'export_work_log',
        ],
        'export' => [
            'export_data', 'attach_export_to_entry',
        ],
        'devideas' => [
            'note_dev_idea', 'list_dev_ideas', 'set_dev_idea_status', 'update_dev_idea', 'remove_dev_idea',
        ],
        'receipts' => [
            'add_expense', 'update_receipt', 'delete_receipt', 'get_expenses', 'export_expenses_csv',
            'mark_expense_reimbursed', 'list_udlaeg', 'attach_email_file',
        ],
        // Income side of the books: invoices/revenue, owner drawings, udlæg reimbursement.
        'bookkeeping' => [
            'add_income', 'update_income', 'get_income', 'mark_invoice_paid', 'add_owner_draw',
            'get_owner_draws', 'mark_expense_reimbursed', 'list_udlaeg', 'get_books', 'get_moms',
            'get_cash', 'record_cash_movement', 'update_cash_movement', 'delete_cash_movement', 'get_change_log', 'restore_change', 'get_profit_loss', 'get_ledger', 'get_trial_balance', 'get_balance_sheet', 'set_balance_item', 'attach_export_to_entry',
            'get_invoice_overview', 'get_moms_by_quarter', 'get_budget', 'get_loan_pack',
            'create_invoice', 'set_company_profile', 'log_trip', 'get_mileage', 'update_trip', 'delete_trip', 'get_driving_distance',
        ],
        'email' => [
            'get_emails', 'read_email', 'mark_emails_read', 'draft_email', 'send_email', 'list_email_accounts', 'attach_email_file',
        ],
        'cycle' => [
            'log_period', 'get_cycle_status', 'remove_period', 'get_connected_cycle', 'log_cycle_day',
        ],
        'feedback' => [
            'list_feedback', 'resolve_feedback', 'set_diagnostics', 'get_voice_log',
        ],
        // The recruiter chat: links per application, caps, conversations and left messages (owner only).
        'recruiter' => [
            'create_recruiter_link', 'list_recruiter_links', 'update_recruiter_link', 'get_recruiter_conversation', 'list_about_entries', 'update_about_entry',
        ],
        // Work something out with code (dates, sun times, unit/money maths, statistics over given data).
        'compute' => [
            'run_python',
        ],
        'reminders' => [
            'set_reminder', 'set_place_reminder', 'list_reminders', 'cancel_reminder', 'resolve_reminder',
            'schedule_task', 'list_scheduled_tasks', 'set_scheduled_task_active', 'update_system_task', 'cancel_scheduled_task',
            'create_routine', 'update_routine', 'run_routine', 'undo_routine', 'get_sensor_setup', 'save_region', 'where_am_i', 'save_place', 'list_places',
        ],
        // Tracked movement (OwnTracks raw points; private per user).
        'location' => [
            'get_location_day', 'get_location_tracking_setup',
            'save_place', 'list_places', 'update_place', 'delete_place', 'save_region', 'where_am_i',
            'get_stays', 'get_trips', 'suggest_places',
        ],
        'settings' => [
            'get_settings', 'update_setting', 'get_appearance', 'set_notification_banner', 'set_notification',
        ],
        // Meta "what can you do / how does X work" questions → the capability-reference tool.
        'help' => [
            'explain_capabilities', 'get_call_log',
        ],
    ];

    /**
     * group => trigger substrings (lowercased). Substring match errs toward
     * inclusion, but avoid substrings that appear inside unrelated common words
     * (e.g. "row" in "tomorrow") — a spurious match wrongly narrows and suppresses
     * the all-fallback. Short/risky words are space-padded to act as whole words.
     */
    private const KEYWORDS = [
        'workouts' => [
            'emom', 'stopwatch', 'interval timer', 'workout timer', 'tabata', 'set a timer', 'start a timer', 'timer for', 'countdown', 'stopur', 'nedtælling',
            'workout', 'exercise', 'gym', 'squat', 'bench', 'deadlift', 'lunge', 'curl',
            'pull-up', 'pullup', 'push-up', 'pushup', 'rowing', 'overhead press', 'shoulder press',
            'leg press', 'chest press', 'bicep', 'tricep', 'reps', ' rep ', ' lift ', 'lifted',
            'lifting', 'weightlift', 'personal record', ' pr ', ' 1rm', 'training',
            // progression / getting stronger
            'progress', 'progression', 'stronger', 'getting strong', 'over time', 'trend',
            'fremgang', 'stærkere', 'udvikling',
            // merging exercise name variants
            'same exercise', 'same lift', 'standardi', 'samme øvelse',
            // planning
            'workout plan', 'training plan', 'my plan', 'workout program', 'training program', 'routine', 'session',
            'share the programme', 'share my programme', 'share the schedule', 'train together', 'træne sammen', 'del programmet', 'del træningsprogrammet', 'training programme', 'workout programme', 'my programme', 'træningsprogram', 'træningsplan', 'program for uge', 'uge 4', 'uge 5', 'week 4', 'week 5', 'hvad skal jeg træne', 'what should i train',
            'schedule my', "what's left", 'remaining', 'done with', 'checklist', 'tick off',
            // Danish
            'træn', 'motion', 'løft', 'øvelse', 'bænkpres', 'dødløft', 'markløft',
            'gentagelser', 'kropsvægt', 'fitness',
            // working weights / percentages / relative load (training_load)
            'percent of my', '% of my', 'working weight', 'relative to my', 'same relative', 'my max',
            'procent af', '% af min', 'arbejdsvægt', 'i forhold til min', 'min max', 'kg for',
            'træningsplan', 'træningsprogram', 'rutine', 'skema', 'færdig med', 'mangler jeg', 'i dag skal',
        ],
        // Personal wishlist is explicit-only now — the everyday "list"/"buy"/"shopping"
        // words route to the shared shopping list instead.
        'wishlist' => [
            'wishlist', 'wish list', 'gift', 'gifts',
            // Danish (" gave" avoids matching opgave/udgave; also catches gaver/gavekort)
            'ønskeliste', 'ønskeseddel', ' gave',
        ],
        'shopping' => [
            'my lists', 'all my lists', 'rename the list', 'rename list', 'omdøb listen', 'omdøb pakkelisten', 'mine lister', 'alle mine lister',
            'shopping', 'grocer', 'the list', 'our list', 'shared list', 'a list', 'shopping list',
            ' buy ', 'need to buy', 'we need', 'pick up', 'picked up', 'ran out', 'cross off',
            'check off', 'tick off', 'checked off', 'clear the list', 'on the list', 'off the list',
            // To-do / task lists are named shared lists too (same tools, checklist card).
            'to-do', 'todo', 'to-do list', 'task list', 'checklist', 'check list',
            // Danish (køb also catches indkøb/købe/køber)
            'køb', 'indkøb', 'dagligvarer', 'mangler', 'skal bruge', 'løbet tør', 'kryds af',
            'på listen', ' liste', 'streg', 'huskeliste', 'gøremål', 'opgaveliste', 'tjekliste', 'to-do liste',
            // Per-list grouping on/off (dev idea: lists that shouldn't be grouped into categories)
            'group', 'ungroup', 'grouping', 'gruppér', 'gruppere', 'gruppering', 'kategoriser', 'kategorisering',
        ],
        'calendar' => [
            'calendar', 'event', 'schedule', 'appointment', 'meeting', ' meet', 'busy', ' free ', 'availab',
            'remind', 'agenda', 'plans', 'today', 'tomorrow', 'tonight', 'this week', 'next week',
            'weekend', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday',
            'my month', 'this month', 'next month', 'month view', 'month overview',
            // Danish
            'kalender', 'aftale', 'møde', 'begivenhed', 'påmind', 'i dag', 'i morgen', 'i aften',
            'min måned', 'denne måned', 'næste måned', 'månedsoversigt', 'måneden',
            'i weekenden', 'næste uge', 'denne uge', 'travlt', 'ledig', 'planer',
            'mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag', 'søndag',
        ],
        'instructions' => [
            'remember', 'from now on', 'always ', 'prefer', 'forget', 'instruction', 'by default',
            // Danish
            'husk', 'fra nu af', 'foretræk', 'glem', 'som standard', 'altid',
        ],
        'profile' => [
            'call me ', 'my name', 'change my name', 'rename me', 'i am called', "i'm called",
            // Danish
            'kald mig', 'mit navn', 'skift mit navn', 'omdøb', 'jeg hedder',
        ],
        'memory' => [
            'about me', 'know about me', 'what do you know', 'my profile', 'remember that',
            'remember this', 'forget that', 'you know about', 'my details', 'who i am', 'note that',
            // Danish
            'om mig', 'hvad ved du', 'ved du om mig', 'husk at jeg', 'glem at', 'hvem er jeg',
            'mine oplysninger', 'min profil', 'noter at',
        ],
        'connections' => [
            'connect', 'connection', 'buddy', 'partner', 'share my', 'share their', 'sharing',
            ' accept', 'request', 'disconnect', 'friend',
            // Granting/permission phrasings — "give X permission to log for me", changing what
            // a connection may do (→ update_connection_sharing). "permission"/"behalf" are
            // distinctive; "give access"/"grant access" avoid the too-common bare "access".
            'permission', 'give access', 'grant access', 'behalf', 'log for me', 'log workouts for',
            // Danish
            'forbind', 'del med', 'deler', 'anmodning', 'accepter', 'afbryd', 'kæreste', 'makker',
            // "giv X lov til …", "tilladelse", "adgang til", "på mine/hans vegne", "logge for mig"
            'lov til', 'tilladelse', 'giv adgang', 'adgang til', 'vegne', 'logge for mig', 'logge træning for',
            // Asking someone to share: "give me access", "kan hun give mig adgang", "få adgang"
            ' me access', 'get access', 'mig adgang', 'få adgang',
            // "del mine/min/mit … med X" / "dele mine …" (share my …) — padded so "del" alone never matches
            ' del mine ', ' del min ', ' del mit ', ' dele mine ', ' dele min ', ' dele mit ',
        ],
        'admin' => [
            'invite', 'new user', 'add user', 'create account', 'sign up', 'signup',
            // Danish
            'inviter', 'invitation', 'ny bruger', 'opret', 'tilmeld',
        ],
        'vinyls' => [
            'vinyl', 'vinyls', ' lp ', ' album', 'turntable', 'pressing', 'discogs', 'listened',
            'my collection', 'record collection', ' genre', 'artist',
            'recommend', 'similar to', 'listen to next', 'what should i listen', 'my taste',
            'a fit for', 'put on next', 'should i buy this record',
            // Danish
            'plade', 'pladesamling', 'lytte', 'kunstner', 'anbefal',
        ],
        'kiosk' => [
            'kiosk', 'wall display', 'wall screen', 'wall tablet', 'vægdisplay', 'væg-display', 'skærm på væggen', 'tablet på væggen',
        ],
        'power' => [
            'electricity', 'power price', 'power cost', 'smart plug', 'plug', 'plugs', 'power profile', 'run profile', 'programme', 'program of the', 'cheapest time to run', 'per run', 'white goods', 'appliance', 'consumption', 'watt', 'watts', 'forbrug', 'stikkontakt', 'spot price', 'spotprice', 'kwh', 'tariff', 'cheapest hour',
            'cheapest time', 'cheapest when', 'cheap power', 'dishwasher', 'washing machine', 'tumble dryer', 'charge the car',
            // Danish
            'elpris', 'strøm', 'spotpris', 'kilowatt', 'tarif', 'billigste time', 'billigste tid', 'billig strøm', 'opvasker',
            'vaskemaskine', 'tørretumbler', 'oplade bilen',
        ],
        'weather' => [
            'weather', 'forecast', 'temperature', ' rain', 'raining', 'sunny', ' wind ', 'windy',
            'how cold', 'how hot', 'umbrella', 'degrees outside',
            // Danish. Leading spaces on stems that hide inside common (often dev-context)
            // words: " regn" not "afregning" (billing), " grader" not "opgradering" (upgrade).
            'vejr', 'vejrudsigt', 'udsigt', ' regn', 'temperatur', ' grader', 'blæs', 'koldt',
            ' kold', 'varmt', ' sol ', 'solskin', 'sne', 'byger', 'paraply',
        ],
        // "work" alone is avoided (it's inside "workout"); use specific phrases.
        'worktime' => [
            ' clock', 'clock in', 'clock out', 'clocked', 'clock-in', 'clock-out', 'work hours', 'hours worked',
            'worked ', 'at work', 'left work', 'arrived at work', 'timesheet', 'time sheet', 'timeseddel', 'timesedler', 'timeliste', 'time tracking',
            'on the clock', 'still clocked', 'when did i arrive', 'how long have i worked',
            'punch', 'punched', 'punch in', 'punch out',
            // schedule, days off, ahead/behind (set_work_schedule, add_work_absence, get_work_balance, suggest_work_holidays)
            'ahead or behind', 'behind on', 'ahead on', 'flex balance', 'flextid', 'overtid', 'afspadser', 'work schedule', 'my schedule', 'arbejdsplan', 'normtid', 'on holiday', 'my holiday', 'vacation', 'sick day', 'public holiday', 'helligdag', 'ferie', 'feriedag', 'sygedag', 'syg i ', 'holiday days', 'days off',
            // changing a session / getting back what was deleted (update_work_session, get_change_log, restore_change)
            'what did you delete', 'what did you change', 'what was deleted', 'bring back', 'bring it back', 'undelete', 'gendan', 'hvad slettede du', 'hvad ændrede du', 'change the end', 'change the start', 'ret udstempling', 'ret indstempling',
            // hours over a period / bar chart + "how much did I work" style totals
            'how much did i work', 'how much have i worked', 'how much i worked', 'did i work', 'how many hours',
            'hours per', 'per day', 'per week', 'per month', 'each day', 'each week', 'each month',
            'this month', 'last month', 'per måned', 'per uge', 'denne måned', 'sidste måned', 'timer om',
            // working from home (the morning "Working from home today?" push → clock in)
            'working from home', 'work from home', 'wfh', 'hjemmefra', 'not working today',
            // the automatic (location-derived) work clock
            'automatic clock', 'auto clock', 'auto-clock', 'location clock', 'work clock',
            'auto-stempling', 'automatisk stempling', 'automatisk ur',
            // Danish (arbejd* covers arbejde/arbejdstid/arbejdstimer; stempl* covers stemple/stempling)
            'arbejd', 'på arbejde', 'stempl', 'tidsregistrering', 'mødetid', 'arbejdstid',
            // workplaces that are one
            'same workplace', 'same work', 'one workplace', 'count as one', 'samme arbejdsplads', 'samme sted',
        ],
        // What I DID at work (free-text log per job), distinct from clock-in hours above.
        'worklog' => [
            'work log', 'worklog', 'what did i do', 'what i did', 'what i got done', 'log what',
            'log my work', 'log that i',
            // Danish
            'arbejdslog', 'hvad lavede jeg', 'hvad har jeg lavet', 'hvad jeg lavede', 'loggede',
            'log mit arbejde', 'log hvad', 'noter hvad jeg',
        ],
        // Files of data the user can send on (the read tools' results as CSV / a printable page).
        'export' => [
            'export', 'eksport', 'download', 'csv', 'spreadsheet', 'regneark', 'save as pdf', 'as a pdf', 'som pdf',
            'timeseddel', 'timesedler', 'timeliste', 'timesheet', 'time sheet', 'send to the customer', 'send to the client', 'til kunden',
        ],
        'devideas' => [
            'dev ide', 'dev idé', 'dev-ide', 'dev-idé', 'idé til appen', 'ide til appen', 'idé til kachow', 'ide til kachow', 'udviklingsidé', 'udviklingside',
            'for later', 'for the backlog', 'to the backlog', 'add to backlog', 'backlog', 'dev idea',
            'feature idea', 'app idea', 'idea for the app', 'note this idea', 'note an idea',
            'improvement idea', 'build later', 'develop', 'my ideas', 'noted ideas',
            'idea #', 'ideas #', 'ideas in progress', 'mark idea', 'update idea', 'edit idea', 'idea details',
            'export ideas', 'export idea', 'high priority idea', 'prioritise idea', 'prioritize idea',
            'idé #', 'ide #', 'ideer #', 'udviklingsliste', 'eksporter ideer', 'idéens detaljer',
            // Danish (udviklingside* covers udviklingsidé/-ideer plain-e; udviklingsidé has the
            // accented é so it needs its own entry; assistenten skal = "the assistant should …")
            'til senere', 'til backlog', 'ide til app', 'app-ide', 'funktion senere', 'mine ideer',
            'udviklingside', 'udviklingsidé', 'idé til assistent', 'ide til assistent',
            'gem denne idé', 'gem denne ide', 'gem idé', 'gem ide', 'assistenten skal', 'noteret idé',
        ],
        'receipts' => [
            'expense', 'expenses', 'receipt', 'receipts', 'moms', 'vat', 'deductible', 'write off',
            'write-off', 'i paid', 'paid for', 'business cost', 'reimburse', 'reimbursed', 'log a cost',
            'how much have i spent', 'have i spent', 'what have i spent', 'spending', 'my spend',
            'export', 'csv', 'accountant', 'bookkeeping', 'udlæg', 'udlaeg', 'laid out', 'out of pocket',
            'paid privately', 'paid it myself', 'lagde ud', 'lagt ud', 'refunder', 'refunderet',
            // Danish
            'udgift', 'udgifter', 'kvittering', 'bilag', 'fradrag', 'regning', 'jeg betalte', 'moms',
            'hvad har jeg brugt', 'brugt på', 'regnskab', 'bogføring', 'eksport', 'revisor',
        ],
        // Income side of the books: invoices issued, revenue in, outstanding debtors,
        // owner drawings (pay-to-self), udlæg reimbursement, VAT-return figures.
        'bookkeeping' => [
            'income', 'invoice', 'invoiced', 'invoicing', 'revenue', 'turnover', 'earned', 'earnings',
            ' sales', 'a customer paid', 'got paid', 'owes me', 'owe me', 'outstanding invoice',
            'still outstanding', 'debtor', 'debtors', 'sent them a', 'sent an invoice', 'sent a bill',
            'issued an invoice', 'billed them', 'sendte en faktura', 'sendte dem', 'sendt en faktura',
            'nemhandel', 'faktura', 'fakturer', 'fakturere', 'faktureret', 'fakturering',
            // generate an invoice / company (seller) profile
            'create an invoice', 'generate an invoice', 'make an invoice', 'make me an invoice',
            'lav en faktura', 'opret en faktura', 'opret faktura', 'skriv en faktura', 'send a bill to',
            'company details', 'company profile', 'my cvr', 'cvr number', 'cvr-nummer', 'virksomhedsoplysninger',
            'payment details', 'my company is', 'min virksomhed', 'set my company',
            // ledger / saldobalance / balance sheet (lånepakke)
            'ledger', 'kassekladde', 'bogføringsjournal', 'posteringer', 'saldobalance', 'kontospecifikation', 'trial balance', 'balance sheet',
            'balance pr', 'balancen', 'egenkapital', 'equity', 'status pr', 'aktiver', 'passiver', 'vedhæft', 'vedhæfte', 'attach the', 'attach it', 'attach a file', 'lånepakke', 'loan pack', 'regnskab til banken', 'bogholder', 'regnskabspakke', 'fakturaoversigt', 'moms pr. kvartal', 'momsoversigt', 'budget', 'resultatopgørelse', 'debitorer',
            'indtægt', 'indtægter', 'omsætning', 'tjent', 'indtjening', 'debitor', 'skylder mig', 'udestående',
            // owner drawings / paying yourself (avoid bare "draw" — matches drawn/withdrawer/etc.)
            'owner draw', 'pay myself', 'paid myself', 'pay to myself', 'take out of the business',
            'private withdrawal', 'privat hævning', 'hævning', 'hævede', 'hæve til mig', 'min løn',
            'løn til mig selv', 'udbetale til mig',
            // udlæg + reimbursement (shared with receipts)
            'udlæg', 'udlaeg', 'lagde ud', 'lagt ud', 'reimburse', 'reimbursed', 'refunder', 'refunderet',
            // moms return figures + the quarterly momsafregning card
            'moms return', 'moms afregning', 'momsafregning', 'momsangivelse', 'salgsmoms', 'købsmoms',
            'vat return', 'tilsvar', 'how much moms', 'how much vat', 'moms this quarter', 'moms due',
            'moms deadline', 'hvor meget moms', 'betale i moms', 'moms skal jeg betale', 'moms frist',
            // cash position / expected bank balance
            'bank balance', 'account balance', 'in my account', 'in the account', 'in my bank',
            'how much money do i have', 'do i actually have', 'money do i have', 'free to spend', 'cash position',
            'liquidity', 'kontosaldo', 'på kontoen', 'på min konto', 'hvor meget står der', 'likviditet',
            'hvor meget kan jeg bruge', 'hvor meget har jeg', 'bank fee', 'bankgebyr', 'gebyr',
            'paid moms', 'betalte moms', 'betalt moms', 'put into the business', 'indskud',
            // the bookkeeping cockpit / overview
            'my books', 'the books', 'open bookkeeping', 'bookkeeping overview', 'financial overview',
            'how are my finances', 'my finances', 'profit and loss', ' p&l', 'reserve', 'set aside',
            'resultatopgørelse', 'resultat', 'profit this', 'my profit', 'expenses by category', 'earn this',
            'am i in profit', 'net result', 'bundlinje', 'hvad er mit overskud', 'mit resultat',
            // mileage / driving (kørsel)
            'mileage', 'kørsel', 'koersel', 'kørselsfradrag', 'kørte', 'i drove', 'drove to', 'driving deduction',
            'kilometer', 'km to the customer', 'business driving', 'erhvervskørsel', 'befordring', 'befordringsfradrag',
            'drove today', 'log my driving', 'driving days', 'registrér kørsel', 'registrer kørsel', 'min kørsel',
            // mileage destinations + commuting (per-place: a customer vs a fixed workplace)
            'destination', 'køredestination', 'commute', 'commuting', 'pendling', 'pendler', 'workplace',
            'arbejdssted', 'add destination', 'new destination', 'ny destination', 'tilføj destination',
            'distance to', 'afstand til',
            // correcting / deleting logged trips
            'trip', 'trips', 'the drive', ' ture', 'turen', 'turene', 'køretur', 'slet kørsel', 'ret kørsel',
            // map distance lookup (address → km)
            'how far', 'how far is', 'distance from', 'distance between', 'hvor langt', 'hvor langt er der',
            'afstand', 'afstanden', 'home to', 'hjem til', 'log home to', 'kør fra', 'from home to',
            // kørebog suggestions (phase 5)
            'drives to log', 'driving to log', 'suggested drives', 'trips to log', 'any driving to log',
            'foreslåede ture', 'ture at logge', 'kørsel at registrere',
            'mit regnskab', 'regnskabsoversigt', 'åbn regnskab', 'åbn bogføring', 'bogføringen',
            'overblik over økonomi', 'mine finanser', 'overskud', 'hensæt',
        ],
        'email' => [
            'email', 'e-mail', ' mail', 'inbox', 'gmail', 'outlook', 'hotmail', 'unread',
            'reply to', 'draft', 'compose', 'my messages', 'new mail', 'check my mail',
            'mark as read', 'mark read', 'mark them all as read',
            // Danish (indbakke=inbox, ulæst=unread, skriv til=write to, svar på=reply to)
            'indbakke', 'ulæst', 'skriv en mail', 'skriv til', 'svar på mail', 'post fra', 'e-post',
            'markér som læst', 'marker som læst', 'markér alle som læst',
        ],
        // Menstrual cycle tracking. " cycle" is space-padded so it doesn't match inside
        // bicycle/recycle/motorcycle; "period" is common enough in context to include.
        'cycle' => [
            'period', 'menstru', ' cycle', 'my cycle', 'cycle day', 'ovulation', 'ovulating',
            'fertile', 'fertility', 'luteal', 'follicular', ' pms', 'cramps', 'next period',
            'time of the month', 'am i fertile',
            // Danish (menstruation/-scyklus, periode, cyklus, ægløsning, frugtbar, mensen)
            'menstruation', 'menstruationscyklus', 'periode', 'cyklus', 'ægløsning', 'frugtbar',
            'frugtbarhed', 'mensen', 'min menstruation', 'min periode', 'ægløsn',
            // "still going" / bleeding (report #24) — Winter season names too
            'bleeding', 'still bleeding', 'bløder', 'blødning', 'winter', 'vinter', 'in spring',
            // mood/energy day logging (ID 4)
            'mood', 'my energy', 'energy level', 'energy is', 'how i feel', 'feel today', 'exhausted',
            'drained', 'humør', 'humor', 'energi', 'drænet', 'jeg føler',
        ],
        'location' => [
            'where was i', 'where have i been', 'where did i go', 'my location', 'location tracking',
            'track my location', 'tracking', 'owntracks', 'own tracks', 'my route', 'on the map', 'on a map',
            'map of my', 'my movement', 'gps',
            // places (phase 2)
            'my places', 'a place', 'this place', 'the place', 'where i am', "where i'm", 'mark here', 'save place',
            'new place', 'geofence', 'radius', 'workplace',
            // regions and coordinates
            'east of', 'west of', 'north of', 'south of', 'koordinat', 'coordinate', 'lat ', 'er jeg øst', 'er jeg vest', 'øst for', 'vest for', 'nord for', 'syd for', 'how far am i', 'hvor langt er jeg',
            // Danish: sted/steder, "gem stedet", "hvor jeg er", arbejdsplads
            'mine steder', 'stedet', ' sted ', 'steder', 'hvor jeg er', 'gem her', 'nyt sted', 'arbejdsplads', 'radius',
            // timeline / stays / trips (phase 3)
            'timeline', 'my day', 'what did i do today', 'when did i leave', 'when did i get to', 'how many times was i',
            'my trips', 'how far did i', 'suggest places', 'stay radius',
            'tidslinje', 'min dag', 'hvornår tog jeg', 'hvornår kom jeg', 'hvor mange gange var jeg', 'mine ture',
            'hvor langt gik', 'hvor langt kørte', 'foreslå steder',
            // Danish
            'hvor var jeg', 'hvor har jeg været', 'hvor tog jeg', 'min placering', 'lokation', 'sporing',
            'på kortet', 'kort over', 'min rute', 'mine bevægelser', 'positionsdata',
        ],
        'settings' => [
            'setting', 'settings', 'banner', 'preference', 'notification', 'notifications', 'notifikation', 'notifikationen', 'notifikationer', 'push message', 'configure', 'which calendar', 'work calendar',
            'use my calendar', 'change calendar', 'calendar for work', 'calendar name',
            // personality / tone dial (the `personality` setting: off/subtle/full)
            'personality', 'your tone', 'tone down', 'tone it down', 'be neutral', 'more neutral', 'hype gym',
            // appearance / theme (the `theme` setting)
            'theme', 'appearance', 'colour scheme', 'color scheme', 'dark mode', 'light mode',
            'lavender', 'disco', 'noir', 'blush', 'choose a theme', 'pick a theme', 'choose theme',
            'pick a look', 'choose a look', 'change the look', 'new look',
            // follow the device's light/dark setting (theme = auto)
            'follow my phone', 'follow my device', 'follow the device', 'match my device', 'match my phone', 'device appearance',
            // Danish
            'indstilling', 'indstillinger', 'konfigurer', 'foretrukne', 'hvilken kalender',
            'arbejdskalender', 'brug min kalender', 'kalender til arbejde', 'kalendernavn',
            'personlighed', 'din tone', 'vær neutral', 'mere neutral', 'skru op for',
            'tema', 'udseende', 'farvetema', 'mørk tilstand', 'lyst tema',
            // (no bare "mørk" — it sits inside "Mørkholm")
            'lys tilstand', 'gør det mørk', 'gør det lys', 'mørkt udseende', 'lyst udseende', 'følg min telefon', 'følg telefonens',
        ],
        // Home devices through the Pico home agent (Hue lights, later thermostats).
        'home' => [
            'hue', 'philips', 'show my home', 'show the home', 'vis mit hjem', 'vis lysene', 'home card', ' colour', ' color', 'red light', 'blue light', 'farve', ' lights', ' light ', 'the light', 'lamp', 'lamps', 'brightness', 'dim the', 'pico',
            'home agent', 'shelly', 'gateway script', 'thermostat', 'radiator', 'heating', 'probe', 'valves report', 'new light', 'added a light', 'renamed a light', 'light list',
            // Danish
            'lys i', 'lyset', 'lamper', 'lampe', 'tænd lys', 'sluk lys', 'lysstyrke', 'termostat', 'varmen', 'hjemmeagent',
        ],
        // One-off push reminders ("remind me to … at …").
        'reminders' => [
            'remind me', 'reminder', 'remind', 'set a reminder', 'don\'t let me forget', 'dont let me forget',
            'ping me', 'nudge me', 'wake me',
            // Answering a reminder that fired (resolve_reminder)
            'mark the reminder', 'tick off the reminder', 'approve the reminder', 'open reminders', 'nudge me again', 'remind me again',
            'afslut påmindelsen', 'åbne påmindelser', 'ticked the reminder', 'ticked it by mistake', 'untick the reminder', 'restore the reminder',
            'put the reminder back', 'reopen the reminder', 'fortryd påmindelsen',
            // Location-triggered reminders (set_place_reminder)
            'next time i\'m at', 'next time im at', 'next time i am at', 'next time i get to', 'when i arrive at',
            'when i get to', 'næste gang jeg er', 'næste gang jeg kommer', 'når jeg kommer til', 'når jeg ankommer',
            // Recurring/scheduled checks (schedule_task et al.)
            'every day', 'once a day', 'every hour', 'every week', 'recurring', 'scheduled task',
            'every weekday', 'weekdays at', 'every morning', 'every evening', 'every night', 'every 15 minutes',
            'every 30 minutes', 'every 10 minutes', 'every 5 minutes',
            // Managing them: the card, pause/resume, the built-in system jobs
            'scheduled tasks', 'my scheduled', 'what have i scheduled', 'pause the task', 'pause that task', 'pause task',
            'resume the task', 'resume that task', 'resume task', 'deactivate the task', 'activate the task',
            'pause the', 'resume the', 'pause my', 'resume my', 'deactivate', 'turn off the check', 'stop the check',
            'system task', 'system job', 'cron job', 'background job', 'the dispatcher', 'last run of',
            // Website watching = a scheduled task that opens the page each run.
            'watch this page', 'watch the page', 'watch this site', 'watch the site', 'monitor this', 'monitor the',
            'keep an eye on', 'back in stock', 'tell me when the price', 'tell me if the price',
            'hold øje med', 'overvåg', 'på lager igen', 'sig til når prisen',
            // Routines (create_routine / run_routine): "when I say X do Y", "when I leave home …"
            'routine', 'routines', 'rutine', 'rutiner', 'automation', 'automatisering',
            // complaints about what a routine / task sends (update_routine notify=false, set_scheduled_task_active)
            'recorded steps', 'recorded step', 'the notification', 'notification for', 'notifications for', 'no notification', 'stop notifying', 'tells you every time', 'tell me every time', 'notifikation', 'optagede trin', 'melder hver gang', 'when i say', 'when i leave', 'when i arrive',
            'when i get home', 'when i go to', 'når jeg siger', 'når jeg forlader', 'når jeg går', 'når jeg kommer hjem',
            'i\'m leaving', 'im leaving', 'i am leaving', 'i\'m home', 'im home', 'jeg smutter', 'jeg går nu', 'jeg er hjemme', 'good night routine', 'sensor', 'light level', 'lysniveau', 'light sensor', 'lyssensor', 'undo that', 'undo it', 'put it back', 'put them back', 'fortryd', 'sæt det tilbage',
            // Danish
            'mind mig', 'påmind', 'paamind', 'påmindelse', 'glem ikke at minde', 'husk mig på', 'husk mig pa',
            'hver dag', 'hver uge', 'hver time', 'tilbagevendende', 'planlagt opgave',
            'hver hverdag', 'alle hverdage', 'hver morgen', 'hver aften', 'hver nat', 'hvert kvarter',
            'hvert 15. minut', 'hvert 30. minut',
            'planlagte opgaver', 'mine planlagte', 'sæt opgaven på pause', 'genoptag opgaven', 'systemopgave', 'baggrundsjob',
            'sæt på pause', 'på pause', 'genoptag', 'deaktiver',
        ],
        // Developer/admin: reviewing user "report to developer" feedback + diagnostics toggle.
        'recruiter' => [
            'recruiter assistant', 'what does the recruiter', 'about entries', 'visibility', 'recruiter', 'recruiters', 'recruiter link', 'recruiter chat', 'link for the application', 'job posting', 'job application', 'application link', 'meet link',
            // Danish
            'rekrutterer', 'rekrutteringslink', 'ansøgningslink', 'link til ansøgningen', 'jobopslag', 'stillingsopslag', 'jobansøgning',
        ],
        'compute' => [
            'calculate', 'compute', 'work out', 'how many days', 'how many hours', 'how long until', 'sunset', 'sunrise', 'dusk', 'convert ', 'percent of', 'percentage', 'average of', 'standard deviation', 'run python', 'with python',
            // Danish
            'beregn', 'regn ud', 'hvor mange dage', 'hvor mange timer', 'hvor lang tid til', 'solnedgang', 'solopgang', 'omregn', 'procent af', 'gennemsnit af', 'med python',
        ],
        'feedback' => [
            'feedback report', 'feedback reports', 'user reports', 'bug report', 'bug reports',
            'error report', 'error reports', 'reported', 'any feedback', 'what did users report',
            'diagnostics', 'thought logging', 'capture thoughts', 'mark report',
            // "report(ed) to the developer" phrasings — distinct from dev ideas.
            'to the developer', 'to developer', 'report anything', 'did anyone report',
            'any reports', 'reports from users',
            // The voice (Gemini Live) log
            'voice log', 'voice session', 'voice sessions', 'voice errors', 'stemmelog', 'stemmesession',
            // Danish
            'feedback', 'fejlrapport', 'fejlrapporter', 'brugerrapport', 'rapporter',
            'hvad har brugerne rapporteret', 'til udvikleren', 'rapporteret noget',
        ],
        // Meta questions about the assistant itself. Kept to distinctly-meta phrases so an
        // ordinary task ("can you add milk") doesn't over-trigger — a spurious hit here is
        // cheap (one extra tool) but the phrases below still aim to be clearly about capabilities.
        'help' => [
            'what can you do', 'what do you do', 'what can i ask', 'what are you able',
            'your capabilities', 'what features', 'what can this app', 'what does the app',
            'how can you help', 'what can you help', 'what can you help me with', 'who are you',
            'what are you', 'able to help', 'do you have a way', 'is there a way to',
            'how do i use', 'how does', 'how do you ', 'what tools do you', 'everything you can',
            // Danish
            'hvad kan du', 'hvad kan du gøre', 'kan du hjælpe', 'hvad kan jeg', 'dine funktioner',
            'hvem er du', 'hvad er du', 'hvilke funktioner', 'hvad kan appen', 'hvad kan denne app',
            'hvordan virker', 'hvordan fungerer', 'hvordan gør du', 'forklar hvordan',
            'hvad kan jeg bruge', 'hvordan bruger jeg',
            // the raw log of what the assistant did (get_call_log)
            'call log', 'tool log', 'the log of', 'what did you do', 'what have you done', 'what did you just do', 'show the log', 'hvad gjorde du', 'hvad har du gjort', 'vis loggen',
        ],
    ];

    /**
     * Exactly the declarations whose name is in $names (a scheduled task's learned tool set), in registry order.
     *
     * @param array<int, array<string, mixed>> $declarations
     * @param list<string> $names
     * @return array<int, array<string, mixed>>
     */
    public static function only(array $declarations, array $names): array
    {
        $want = array_flip($names);

        return array_values(array_filter($declarations, static fn (array $d): bool => isset($want[(string) ($d['name'] ?? '')])));
    }

    /**
     * The tool names of these routing groups (unknown groups are ignored), for the tool-targeting shadow (ToolRanker).
     *
     * @param list<string> $groups
     * @return list<string>
     */
    public static function toolsFor(array $groups): array
    {
        $out = [];
        foreach (self::groupTools($groups) as $tools) {
            foreach ($tools as $tool) {
                $out[$tool] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * Each known routing group's tool names (unknown groups are left out).
     *
     * @param list<string> $groups
     * @return array<string, list<string>>
     */
    public static function groupTools(array $groups): array
    {
        $out = [];
        foreach ($groups as $g) {
            if (isset(self::GROUPS[$g])) {
                $out[$g] = self::GROUPS[$g];
            }
        }

        return $out;
    }

    /**
     * Returns the subset of $declarations relevant to $message (or all of them if
     * nothing matched).
     *
     * $recentContext is a little prior conversation (e.g. the last user message or
     * two) so a keyword-less follow-up inherits its domain: "how's the weather?"
     * then "and tomorrow?" should still offer the weather tools, not just calendar.
     * Extra tools from stale context are harmless (the class only ever narrows when
     * confident); dropping a needed tool is the failure we avoid.
     *
     * @param array<int, array<string, mixed>> $declarations
     * @return array<int, array<string, mixed>>
     */
    public static function select(array $declarations, string $message, string $recentContext = '', array $userTerms = []): array
    {
        $groups = self::matchGroups($message, $recentContext, $userTerms);

        if ($groups === []) {
            // Ambiguous → the bounded everyday set instead of all ~90 tools (smaller,
            // faster payload). The final safety net below still sends all if this
            // somehow filters to nothing.
            $groups = self::CORE_FALLBACK;
        }

        $allowed = [];
        foreach ($groups as $group) {
            foreach (self::GROUPS[$group] as $name) {
                $allowed[$name] = true;
            }
        }
        // Keep proactive-memory capture available even on narrowed turns.
        foreach (self::ALWAYS as $name) {
            $allowed[$name] = true;
        }

        $subset = array_values(array_filter(
            $declarations,
            static fn (array $d): bool => isset($allowed[$d['name'] ?? ''])
        ));

        // Safety net: if filtering somehow left nothing, send all.
        return $subset === [] ? $declarations : $subset;
    }

    /**
     * The domain groups whose keywords match the message (+ recent context). Empty
     * means nothing matched — the caller then falls back to all tools. Kept separate
     * from select() so routing can be unit-tested (bin/routing-test.php) and logged
     * per turn for observability.
     *
     * @return array<int, string> matched group names (in GROUPS order)
     */
    public static function matchGroups(string $message, string $recentContext = '', array $userTerms = []): array
    {
        $text = ' ' . mb_strtolower($message . ' ' . $recentContext) . ' ';

        $groups = [];
        foreach (self::KEYWORDS as $group => $keywords) {
            foreach ($keywords as $keyword) {
                if (str_contains($text, $keyword)) {
                    $groups[] = $group;
                    break;
                }
            }
        }

        // A bare mention of one of the user's OWN workplaces or driving destinations ("logged
        // 9 to 5 at <workplace>") should reach the work and mileage tools. Those names are
        // personal, so they come from the user's data (see AssistantLoop::userRoutingTerms) —
        // never from the keyword lists above, which live in a public repo.
        foreach ($userTerms as $term) {
            $term = trim(mb_strtolower((string) $term));
            if ($term === '' || mb_strlen($term) < 2) {
                continue;
            }
            // Whole word, so a short name can't match inside an unrelated word.
            if (preg_match('/(?<![\p{L}\d])' . preg_quote($term, '/') . '(?![\p{L}\d])/u', $text) === 1) {
                foreach (self::USER_TERM_GROUPS as $g) {
                    $groups[] = $g;
                }
                break;
            }
        }
        $groups = array_values(array_unique($groups));

        // Income and expenses are two halves of ONE bookkeeping conversation: a turn
        // about money often names only one side ("I sent them a 5k invoice" has no
        // expense words; "vat" leans expense). Whenever either matches, offer BOTH so
        // the model can classify money-in vs money-out correctly instead of being boxed
        // into the only toolset it was handed (report #11: an issued invoice got booked
        // as an expense because add_income was never sent).
        $has = array_flip($groups);
        if (isset($has['receipts']) && !isset($has['bookkeeping'])) {
            $groups[] = 'bookkeeping';
        } elseif (isset($has['bookkeeping']) && !isset($has['receipts'])) {
            $groups[] = 'receipts';
        }

        return $groups;
    }

    /** Groups opened by a mention of one of the user's own workplaces / destinations. */
    private const USER_TERM_GROUPS = ['worktime', 'worklog', 'bookkeeping'];

    /** @return array<int, string> all group names (for tests / tooling). */
    public static function groupNames(): array
    {
        return array_keys(self::GROUPS);
    }
}
