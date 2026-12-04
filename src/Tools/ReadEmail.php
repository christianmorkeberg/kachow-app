<?php

declare(strict_types=1);

namespace App\Tools;

use App\Email\EmailService;

/**
 * Tool: fetch one email in full (with body) so the assistant can summarise or
 * answer questions about it. Id comes from get_emails.
 */
final class ReadEmail implements Tool
{
    public function __construct(private EmailService $email)
    {
    }

    public function name(): string
    {
        return 'read_email';
    }

    public function description(): string
    {
        return 'Fetches the full text of one email by id (from get_emails) so you can summarise it or '
            . 'answer questions about it. Pass the email\'s "account" from get_emails (if you omit it, every '
            . 'mailbox is tried). Read-only.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'      => ['type' => 'string', 'description' => 'The email id from get_emails.'],
                'account' => ['type' => 'string', 'description' => 'Which mailbox (email or provider), if several.'],
            ],
            'required' => ['id'],
        ];
    }

    public function execute(array $arguments, int $userId): array
    {
        $id = trim((string) ($arguments['id'] ?? ''));
        if ($id === '') {
            return ['error' => 'An email id is required (get it from get_emails).'];
        }
        if (!$this->email->hasAccounts($userId)) {
            return ['connected' => false, 'error' => 'No email account is connected yet.'];
        }

        $accountId = $this->email->matchAccount($userId, isset($arguments['account']) ? (string) $arguments['account'] : null);

        try {
            if ($accountId === null) {
                // No mailbox named: the id came from a merged list, so find whichever mailbox holds it.
                $found     = $this->email->locate($userId, $id);
                $msg       = $found['message'] ?? null;
                $accountId = $found['account_id'] ?? null;
            } else {
                $msg = $this->email->get($userId, $accountId, $id);
            }
        } catch (\Throwable $e) {
            error_log('read_email: ' . $e->getMessage());
            return ['error' => 'I could not open that email just now.'];
        }
        if ($msg === null) {
            return ['error' => 'I could not find that email.'];
        }

        $data = $msg->toArray(true);

        // The card gets the original HTML (rendered client-side in a sandboxed iframe);
        // the model only ever sees the plain-text body, so its context stays lean/cheap.
        // Cap the HTML so a giant marketing email can't bloat the stored card.
        $render = ['kind' => 'email', 'account_id' => $accountId] + $data;
        if ($msg->bodyHtml !== '') {
            $render['body_html'] = mb_substr($msg->bodyHtml, 0, 400000);
        }

        $out = [
            'email'   => $data,
            '_render' => $render,
        ];
        $links = \App\Support\EmailLinks::extract($msg->bodyHtml);
        if ($links !== []) {
            $out['links'] = $links;   // what the buttons / text links point to (the plain body has none)
            $out['links_note'] = 'These are the links in the email. If the user asks to open / click / follow one (a tracking link, a booking), call fetch_webpage with its url and answer from the page; never invent a link.';
        }
        if ($msg->attachments !== []) {
            $out['note'] = 'The email card lists the attached files with a download button each — tell the user they can download them there (do not paste links). '
                . 'To put one on an expense or invoice use attach_email_file.';
        }

        return $out;
    }
}
