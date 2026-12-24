<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\FeedbackRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\FeedbackDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/**
 * Post-closure feedback (CSAT): creates one feedback invitation per incident
 * when it is resolved/closed, emails a tokenised public link and accepts a
 * one-time satisfaction score plus optional comment. Tokens contain no
 * personal data and are HMAC-signed with the installation secret.
 */
final class FeedbackService
{
    private const TOKEN_TTL_MINUTES = 30 * 24 * 60;

    public function __construct(
        private readonly FeedbackRepositoryInterface $repo,
        private readonly TicketRepositoryInterface $tickets,
        private readonly UserRepositoryInterface $users,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?AppEventService $events = null,
    ) {
    }

    private function allowsRead(AuthContextDTO $ctx): bool
    {
        if ($this->authorization === null) {
            return $ctx->can('app:tiny_tickets:improvement.view') || $ctx->can('app:tiny_tickets:tickets.viewAll');
        }
        return $this->authorization->can($ctx, 'feedback', 'read');
    }

    private function feedbackAccess(AuthContextDTO $ctx, FeedbackDTO $feedback): array
    {
        if ($this->authorization !== null) {
            return $this->authorization->accessMap($ctx, 'feedback', ImprovementPolicies::feedbackObject($feedback), ImprovementPolicies::FEEDBACK_ACCESS_OPERATIONS);
        }
        return ['read' => $this->allowsRead($ctx)];
    }

    /**
     * Ensure a feedback invitation exists for the incident. Idempotent.
     *
     * @return array{feedback:FeedbackDTO,created:bool}
     */
    public function ensureForTicket(TicketDTO $ticket): array
    {
        $existing = $this->repo->findForTicket($ticket->tenantId, $ticket->id);
        if ($existing !== null) {
            return ['feedback' => $existing, 'created' => false];
        }
        $now = Dates::now();
        $feedback = new FeedbackDTO(
            id: Ids::new('fbk'),
            tenantId: $ticket->tenantId,
            ticketId: $ticket->id,
            ticketNumber: $ticket->number,
            ticketTitle: $ticket->title,
            status: 'pending',
            score: null,
            resolved: null,
            comment: null,
            consentContact: false,
            expiresAt: Dates::addMinutes($now, self::TOKEN_TTL_MINUTES),
            submittedAt: null,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->save($feedback);
        return ['feedback' => $feedback, 'created' => true];
    }

    public function tokenFor(FeedbackDTO $feedback): string
    {
        $expires = strtotime($feedback->expiresAt) ?: (time() + self::TOKEN_TTL_MINUTES * 60);
        $payload = self::base64UrlEncode($feedback->tenantId . '|' . $feedback->ticketId . '|' . $expires);
        $signature = hash_hmac('sha256', $payload, $this->users->appSecret());
        return $payload . '.' . $signature;
    }

    /**
     * Public view for the feedback page. Validates token signature/expiry.
     *
     * @return array<string, mixed>
     */
    public function publicView(string $token): array
    {
        [$feedback, $ticket] = $this->resolveToken($token);
        return [
            'ticketNumber' => $feedback->ticketNumber,
            'ticketTitle' => $feedback->ticketTitle,
            'status' => $feedback->status,
            'alreadySubmitted' => $feedback->status === 'submitted',
            'score' => $feedback->score,
            'comment' => $feedback->comment,
            'expiresAt' => $feedback->expiresAt,
        ];
    }

    /**
     * Submit feedback once for a valid unexpired token.
     *
     * @return array<string, mixed>
     */
    public function submit(string $token, array $input): array
    {
        [$feedback, $ticket] = $this->resolveToken($token);
        if ($feedback->status === 'submitted') {
            throw HttpException::conflict('Feedback for this incident has already been submitted. Thank you!', 'feedback_already_submitted');
        }
        $errors = [];
        $score = Input::int($input['score'] ?? null);
        if ($score === null || $score < 1 || $score > 5) {
            $errors['score'] = 'Select a satisfaction score from 1 to 5.';
        }
        $resolved = null;
        if (array_key_exists('resolved', $input) && $input['resolved'] !== null && $input['resolved'] !== '') {
            $resolved = Input::bool($input['resolved'], true);
        }
        $comment = Input::str($input, 'comment', '') ?? '';
        if (mb_strlen($comment) > 2000) {
            $errors['comment'] = 'Comment must be 2000 characters or fewer.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $feedback->status = 'submitted';
        $feedback->score = $score;
        $feedback->resolved = $resolved;
        $feedback->comment = $comment !== '' ? trim($comment) : null;
        $feedback->consentContact = Input::bool($input['consentContact'] ?? false, false);
        $feedback->submittedAt = $now;
        $feedback->updatedAt = $now;
        $this->repo->save($feedback);

        $ticket->events[] = new TimelineEventDTO(
            id: Ids::new('evt'),
            type: 'feedback_received',
            at: $now,
            actorId: null,
            actorName: 'Requester',
            visibility: TimelineEventDTO::VISIBILITY_INTERNAL,
            message: sprintf('Post-closure feedback recorded: %d/5 satisfaction score.', $score),
            meta: ['feedbackId' => $feedback->id, 'score' => $score, 'resolved' => $resolved],
        );
        $this->tickets->save($ticket);
        $this->events?->emitForTenant(
            $ticket->tenantId,
            'tiny_tickets',
            'ticket.feedback_received',
            [
                'ticketId' => $ticket->id,
                'reference' => $ticket->number,
                'feedbackId' => $feedback->id,
                'score' => $score,
                'resolved' => $resolved,
            ],
            'ticket.feedback_received:' . $feedback->id,
            null,
            null,
            'Requester'
        );

        return ['submitted' => true, 'score' => $score, 'ticketNumber' => $feedback->ticketNumber];
    }

    public function forTicket(string $tenantId, string $ticketId): ?FeedbackDTO
    {
        return $this->repo->findForTicket($tenantId, $ticketId);
    }

    /**
     * Staff list of feedback invitations and responses.
     *
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public function staffOverview(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $all = $this->repo->forTenant($ctx->tenant->id);
        $statusFilter = trim((string) ($params['status'] ?? ''));
        $rows = [];
        foreach ($all as $feedback) {
            if ($statusFilter !== '' && $feedback->status !== $statusFilter) {
                continue;
            }
            $rows[] = $this->toApi($feedback, $ctx);
        }
        return ['items' => $rows, 'summary' => $this->summarize($all)];
    }

    /** @param FeedbackDTO[] $all */
    private function summarize(array $all): array
    {
        $scores = [];
        $pending = 0;
        $byScore = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        $resolvedAgain = 0;
        $responses = 0;
        foreach ($all as $feedback) {
            if ($feedback->status === 'submitted' && $feedback->score !== null) {
                $scores[] = $feedback->score;
                $byScore[$feedback->score] = ($byScore[$feedback->score] ?? 0) + 1;
                $responses++;
                if ($feedback->resolved === true) {
                    $resolvedAgain++;
                }
            } else {
                $pending++;
            }
        }
        $count = count($scores);
        return [
            'total' => count($all),
            'responses' => $responses,
            'pending' => $pending,
            'averageScore' => $count > 0 ? round(array_sum($scores) / $count, 2) : null,
            'satisfactionPercent' => $count > 0 ? (int) round((($byScore[4] + $byScore[5]) / $count) * 100) : null,
            'resolvedOnFirstContactPercent' => $responses > 0 ? (int) round(($resolvedAgain / $responses) * 100) : null,
            'byScore' => $byScore,
        ];
    }

    private function toApi(FeedbackDTO $f, ?AuthContextDTO $ctx = null): array
    {
        $data = $f->toArray();
        $data['expired'] = $f->status === 'pending' && Dates::isPast($f->expiresAt);
        $data['submittedByName'] = $f->consentContact ? 'Requester (contact consented)' : 'Requester';
        if ($ctx !== null) {
            $data['access'] = $this->feedbackAccess($ctx, $f);
        }
        return $data;
    }

    private function requireView(AuthContextDTO $ctx): void
    {
        if (!$this->allowsRead($ctx)) {
            throw HttpException::forbidden('You do not have permission to view post-closure feedback.');
        }
    }

    /**
     * @return array{0:FeedbackDTO,1:TicketDTO}
     */
    private function resolveToken(string $token): array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw HttpException::notFound('This feedback link is invalid or has expired.', 'invalid_feedback_token');
        }
        [$payload, $signature] = $parts;
        $expected = hash_hmac('sha256', $payload, $this->users->appSecret());
        if (!hash_equals($expected, $signature)) {
            throw HttpException::notFound('This feedback link is invalid or has expired.', 'invalid_feedback_token');
        }
        $segments = explode('|', self::base64UrlDecode($payload));
        if (count($segments) !== 3 || $segments[0] === '' || $segments[1] === '' || !ctype_digit($segments[2])) {
            throw HttpException::notFound('This feedback link is invalid or has expired.', 'invalid_feedback_token');
        }
        [$tenantId, $ticketId, $expires] = $segments;
        $feedback = $this->repo->findForTicket($tenantId, $ticketId);
        $ticket = $this->tickets->find($tenantId, $ticketId);
        if ($feedback === null || $ticket === null) {
            throw HttpException::notFound('This feedback link is invalid or has expired.', 'invalid_feedback_token');
        }
        if ((int) $expires < time() || Dates::isPast($feedback->expiresAt)) {
            throw new HttpException(410, 'feedback_expired', 'This feedback link has expired.');
        }
        return [$feedback, $ticket];
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        $padded = str_pad($value, (int) (ceil(strlen($value) / 4) * 4), '=', STR_PAD_RIGHT);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
