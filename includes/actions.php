<?php

declare(strict_types=1);

/**
 * Everything a person can do in the scout, for both the website and the app.
 * Returns the message to show. $beforeWork runs if a search has to happen in this request, so the caller can answer first.
 */
function action_run(array $action, ?callable $beforeWork = null): string
{
    @set_time_limit(150);
    $number = fn(string $key): int => (int) ($action[$key] ?? 0);
    $text = fn(string $key): string => trim((string) ($action[$key] ?? ''));
    return match ($text('type')) {
        'decide' => action_decide($number('product_id'), $number('suggestion_id'), $text('decision'), $text('reason')),
        'note' => action_note($text('note')),
        'delete_note' => note_delete($number('note_id')) ? 'Update undone.' : 'That update is no longer there.',
        'generate' => action_generate(!empty($action['wide']), $beforeWork),
        'unlike' => action_unlike($number('suggestion_id')),
        'tweak' => tweak_decide($number('tweak_id'), !empty($action['apply'])),
        'undo_feedback' => feedback_undo($number('feedback_id')) ? 'Response undone.' : 'That response is no longer there.',
        'correct_feedback' => action_correct($number('feedback_id'), $text('decision'), $text('reason')),
        'review_feedback' => tweaks_maybe_review(true) ? 'Looking over your feedback.' : 'There is nothing new to review.',
        'never_brand' => action_brand($text('brand'), true),
        'allow_brand' => action_brand($text('brand'), false),
        'save_alert' => alert_save($text('email')),
        'check_prices' => watch_prices_now(),
        'check_shops' => watch_shops_now(),
        'more_sales' => sales_next(),
        'clear_errors' => errors_clear() ? 'Errors cleared.' : 'The errors could not be cleared.',
        default => throw new InvalidArgumentException('Unknown action.'),
    };
}

function action_decide(int $productId, int $suggestionId, string $decision, string $reason): string
{
    if (!in_array($decision, ['yes', 'good', 'no'], true)) {
        throw new InvalidArgumentException('Unknown decision.');
    }
    $reason = $decision === 'no' ? $reason : '';
    $learned = $productId > 0 ? product_decide($productId, $decision, $reason) : suggestion_decide($suggestionId, $decision, $reason);
    if ($learned === null) {
        return 'That item had already been answered.';
    }
    tweaks_maybe_review();
    return match ($decision) {
        'yes' => 'Saved to your Shortlist.',
        'good' => 'Noted as a good pick.',
        default => 'Noted that it is not for you.' . ($learned !== '' ? ' Learned: ' . $learned
            : ($reason !== '' ? ' I could not work out what to learn from that reason. You can correct it in Feedback.' : '')),
    };
}

function action_note(string $note): string
{
    $learned = note_add($note);
    return $learned === null ? 'Write a note first.' : trim('Note saved. ' . $learned);
}

function action_generate(bool $wide, ?callable $beforeWork): string
{
    $id = suggestion_job_queue($wide);
    if ($id !== null && !job_spawn('suggestion_job', $id)) {
        // No separate process available, so search in this one.
        if ($beforeWork) {
            $beforeWork();
        }
        suggestion_job_run($id);
    }
    return 'Search started.';
}

function action_unlike(int $id): string
{
    suggestion_unlike($id);
    return 'Removed from your Shortlist.';
}

function action_correct(int $id, string $decision, string $reason): string
{
    $learned = feedback_correct($id, $decision, $reason);
    return $learned === null ? 'That response could not be changed.' : 'Response updated.' . ($learned !== '' ? ' Learned: ' . $learned : '');
}

function action_brand(string $brand, bool $hide): string
{
    $hide ? brand_never_show($brand) : brand_allow($brand);
    return $hide ? 'That brand will stay hidden.' : 'That brand can appear again.';
}
