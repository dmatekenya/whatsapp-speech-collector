<?php
declare(strict_types=1);
/**
 * Masakhane V49: local preflight for the existing, unchanged DigitalOcean
 * text-review contract.  Only approval text is subject to these checks.
 * The upstream service remains the source of truth.
 *
 * Hostinger review limits: 3-55 words (sentence target 8-25), no numeric characters,
 * and the current importer's punctuation set.  This file does not change the
 * upstream policy, candidate text, submitted payload, or audit data.
 */
function tr_v49_validate_review_text(string $kind, string $decision, string $submitted): void
{
    if ($decision !== 'approve') return; // Upstream validates approval text only.
    if (!in_array($kind, ['sentence', 'conversation_starter'], true)) {
        throw new DomainException('Unknown text prompt type. No decision was submitted.');
    }
    if (!preg_match('//u', $submitted)) {
        throw new DomainException('The revised text contains invalid Unicode. No decision was submitted.');
    }
    if (strlen($submitted) > 12000) {
        throw new DomainException('The revised text is too long. No decision was submitted.');
    }
    $cleaned = preg_replace('/\s+/u', ' ', trim($submitted));
    if (!is_string($cleaned)) {
        throw new DomainException('Cannot validate the revised text. No decision was submitted.');
    }
    $words = $cleaned === '' ? [] : preg_split('/\s+/u', $cleaned, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($words)) {
        throw new DomainException('Cannot count sentence words. No decision was submitted.');
    }
    $count = count($words);
    $max = 55;
    if ($count < 3 || $count > $max) {
        throw new DomainException(($kind === 'sentence' ? 'Sentences' : 'Conversation starters') .
            ' must contain 3–' . $max . ' words; this text contains ' . $count . '. No decision was submitted.');
    }
    if ($kind === 'sentence') {
        // Python str.isdigit also catches a wider range than ASCII 0-9.
        if (preg_match('/\p{N}/u', $cleaned)) {
            throw new DomainException('Sentence revisions cannot contain digits or numeric symbols under the existing importer policy. Write numbers as words. No decision was submitted.');
        }
        // Mirrors the frozen sentence punctuation rules displayed by the live
        // DigitalOcean text-review service, without modifying that service.
        // Parentheses are deliberately NOT included, e.g. "(MLS)" is invalid.
        if (preg_match('/[^\p{L}\p{M}\s\.,\?!;:\-"\x{201C}\x{201D}\x{0027}\x{2019}\x{2018}\x{02BC}]/u', $cleaned, $match)) {
            $char = (string)($match[0] ?? '');
            if ($char === '(' || $char === ')') {
                throw new DomainException('Parentheses ( ) are not permitted in sentence revisions by the DigitalOcean importer. Remove the brackets while keeping the intended text, then submit again. Your revision has not been sent.');
            }
            throw new DomainException('The revised sentence contains unsupported punctuation or symbols. Use letters, spaces, and ordinary sentence punctuation (. , ? ! ; : - and quotation marks). No decision was submitted.');
        }
    }
    // Backend also enforces its own Unicode normalization and uniqueness;
    // do not attempt to reproduce or override those database rules here.
}
/** Map a *known* backend 422 detail to a safe, useful message. Never echo raw
 * details, arbitrary field values, submitted text, API payloads, or secrets. */
function tr_v49_known_backend_422(mixed $detail): ?string
{
    if (!is_string($detail) || strlen($detail) > 1200) return null;
    $s = strtolower($detail);
    if (str_contains($s, 'unsupported sentence punctuation')) {
        return 'The backend rejected unsupported sentence punctuation. Parentheses and other non-approved symbols are not accepted. Remove them and retry the same assignment.';
    }
    if (str_contains($s, 'sentence digits are blocked')) {
        return 'The backend does not allow digits in sentence revisions. Write numbers in words and retry the same assignment.';
    }
    if (str_contains($s, 'sentence must contain') || str_contains($s, 'sentence must have')) {
        return 'The DigitalOcean backend rejected the sentence length. The portal now permits 3–55 words (target 8–25). If 51–55 words are refused, its separate API validator must be updated before retrying.';
    }
    if (str_contains($s, 'conversation starter must contain') || str_contains($s, 'conversation starter must have')) {
        return 'The DigitalOcean backend rejected the conversation-starter length. The portal now permits 3–55 words. If 41–55 words are refused, its separate API validator must be updated before retrying.';
    }
    if (str_contains($s, 'approved topic') || str_contains($s, 'approved category')) {
        return 'The selected Main domain and Topic did not match the approved DigitalOcean catalog. Choose a topic under the selected domain. If no valid option works, the two catalogs need reconciliation.';
    }
    if (str_contains($s, 'text is too long')) {
        return 'The backend rejected excessive text length. Shorten the revision and retry.';
    }
    if (str_contains($s, 'unsupported text prompt') || str_contains($s, 'unknown text prompt')) {
        return 'The backend does not recognize the prompt type. Reload the assignment and contact the administrator if it continues.';
    }
    return null;
}
