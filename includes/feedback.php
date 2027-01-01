<?php

declare(strict_types=1);

const FEEDBACK_LABELS = ['yes' => 'Save to buy', 'good' => 'Good pick', 'no' => 'Not for me'];
const TWEAK_REVIEW_EVERY = 5;
const TWEAK_REVIEW_GAP = 900;
/** A trait scoring at least this much is left alone when no reason is given. */
const FEEDBACK_LIKED_SCORE = 0.5;
const FEEDBACK_PAGE_SIZE = 20;
/** Older responses are left off the list unless asked for. They are all kept. */
const FEEDBACK_RECENT_DAYS = 30;

function feedback_all(?string $decision = null): array
{
    $sql = "SELECT f.*, COALESCE(f.product_title, s.title) AS title, COALESCE(f.product_url, s.url) AS url,
            COALESCE(p.brand, s.brand) AS brand, COALESCE(p.price, s.price) AS price, COALESCE(p.currency, s.currency) AS currency,
            s.reason AS suggestion_reason, s.status AS suggestion_status
        FROM feedback f
        LEFT JOIN suggestions s ON s.id = f.suggestion_id
        LEFT JOIN products p ON p.url = COALESCE(f.product_url, s.url)";
    $stmt = db()->prepare($sql . ($decision ? ' WHERE f.decision = ?' : '') . ' ORDER BY f.id DESC');
    $stmt->execute($decision ? [$decision] : []);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) {
        $row['weights'] = feedback_weights($row);
        $row['unclear'] = feedback_unclear($row);
    }
    return $rows;
}

/** One page of responses for the website, newest first. */
function feedback_page(array $rows, int $page, bool $older, ?int $now = null): array
{
    $cutoff = ($now ?? time()) - FEEDBACK_RECENT_DAYS * 86400;
    $recent = array_values(array_filter($rows, fn($row) => (int) strtotime((string) $row['created_at']) >= $cutoff));
    $list = $older ? $rows : $recent;
    $pages = max(1, (int) ceil(count($list) / FEEDBACK_PAGE_SIZE));
    $page = max(1, min($page, $pages));
    return [
        'rows' => array_slice($list, ($page - 1) * FEEDBACK_PAGE_SIZE, FEEDBACK_PAGE_SIZE),
        'page' => $page,
        'pages' => $pages,
        'hidden' => count($rows) - count($list),
        // Where the first hidden response falls once they are all listed.
        'older_page' => intdiv(count($list), FEEDBACK_PAGE_SIZE) + 1,
    ];
}

/** The list address for a filter, page and age setting. */
function feedback_url(array $query): string
{
    $keep = [];
    if (is_string($query['show'] ?? null) && isset(FEEDBACK_LABELS[$query['show']])) {
        $keep['show'] = $query['show'];
    }
    if (!empty($query['older'])) {
        $keep['older'] = 1;
    }
    if ((int) ($query['p'] ?? 0) > 1) {
        $keep['p'] = (int) $query['p'];
    }
    return scout_url('feedback') . ($keep ? '?' . http_build_query($keep) : '');
}

function feedback_find(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM feedback WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** The score changes a response made. Older responses did not store them, so they are estimated. */
function feedback_weights(array $row): array
{
    $stored = json_decode((string) ($row['weights_json'] ?? ''), true);
    if (is_array($stored)) {
        return array_map('floatval', $stored);
    }
    $tags = array_values(array_filter(array_map('tag_normalise', array_map('strval', json_decode((string) ($row['tags_json'] ?? '[]'), true) ?: []))));
    $delta = match ($row['decision']) {
        'yes' => empty($row['suggestion_id']) ? 1.8 : 1.5,
        'good' => 0.9,
        default => trim((string) $row['reason']) === '' ? -0.4 : (trim((string) $row['interpretation']) === '' ? -1.2 : -1.0),
    };
    return array_fill_keys($tags, $delta);
}

function feedback_unclear(array $row): bool
{
    return $row['decision'] === 'no' && trim((string) $row['reason']) !== '' && trim((string) $row['interpretation']) === '';
}

function feedback_reverse(array $row): void
{
    foreach (feedback_weights($row) as $tag => $delta) {
        preference_bump($tag, -preference_decayed((float) $delta, (string) $row['created_at']));
    }
}

function feedback_product(array $row): array
{
    $suggestion = [];
    if (!empty($row['suggestion_id'])) {
        $stmt = db()->prepare('SELECT * FROM suggestions WHERE id = ?');
        $stmt->execute([$row['suggestion_id']]);
        $suggestion = $stmt->fetch() ?: [];
    }
    $url = (string) ($row['product_url'] ?: ($suggestion['url'] ?? ''));
    return product_by_url($url) ?? ($suggestion ?: ['url' => $url, 'title' => (string) $row['product_title']]);
}

/** Take back a response and return the item to where it was. */
function feedback_undo(int $id): bool
{
    $row = feedback_find($id);
    if (!$row) {
        return false;
    }
    feedback_reverse($row);
    db()->prepare('DELETE FROM feedback WHERE id = ?')->execute([$id]);
    if (!empty($row['suggestion_id'])) {
        $stmt = db()->prepare('SELECT * FROM suggestions WHERE id = ?');
        $stmt->execute([$row['suggestion_id']]);
        $suggestion = $stmt->fetch();
        if ($suggestion && trim((string) $suggestion['reason']) === '' && !empty($suggestion['product_id'])) {
            // Created only to hold a Sales response.
            db()->prepare('DELETE FROM suggestions WHERE id = ?')->execute([$suggestion['id']]);
        } elseif ($suggestion) {
            db()->prepare("UPDATE suggestions SET status = 'pending', decided_at = NULL, saved_price = NULL, seen_price = NULL, alerted_price = NULL WHERE id = ?")
                ->execute([$suggestion['id']]);
        }
    }
    tweaks_drop_for_feedback($id);
    return true;
}

/** Replace what one response taught the scout. */
function feedback_relearn(array $row, string $decision, string $reason, array $weights, string $interpretation): void
{
    feedback_reverse($row);
    foreach ($weights as $tag => $delta) {
        preference_bump($tag, $delta);
    }
    db()->prepare('UPDATE feedback SET decision = ?, reason = ?, tags_json = ?, weights_json = ?, interpretation = ?, created_at = ? WHERE id = ?')
        ->execute([$decision, $reason, json_encode(array_keys($weights)), json_encode((object) $weights), $interpretation, now_iso(), $row['id']]);
}

function feedback_correct(int $id, string $decision, string $reason): ?string
{
    $row = feedback_find($id);
    if (!$row || !isset(FEEDBACK_LABELS[$decision])) {
        return null;
    }
    $reason = $decision === 'no' ? mb_substr(trim($reason), 0, 500) : '';
    $product = feedback_product($row);
    // Judge what is well liked without the response being replaced.
    $replacing = [];
    foreach (feedback_weights($row) as $tag => $delta) {
        $replacing[$tag] = preference_decayed((float) $delta, (string) $row['created_at']);
    }
    [$weights, $interpretation] = feedback_learn($product, $decision, $reason, 1.0, $replacing);
    feedback_relearn($row, $decision, $reason, $weights, $interpretation);
    if (!empty($row['suggestion_id'])) {
        $price = $decision === 'yes' ? ($product['price'] ?? null) : null;
        db()->prepare('UPDATE suggestions SET status = ?, decided_at = ?, saved_price = ?, seen_price = ?, alerted_price = NULL WHERE id = ?')
            ->execute([$decision, now_iso(), $price, $price, $row['suggestion_id']]);
    }
    tweaks_drop_for_feedback($id);
    return $interpretation;
}

function tweaks_list(string $status = 'open'): array
{
    $stmt = db()->prepare('SELECT * FROM tweaks WHERE status = ? ORDER BY id DESC');
    $stmt->execute([$status]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) {
        $row['payload'] = json_decode((string) $row['payload_json'], true) ?: [];
    }
    return $rows;
}

function tweaks_open_count(): int
{
    return (int) db()->query("SELECT COUNT(*) FROM tweaks WHERE status = 'open'")->fetchColumn();
}

function tweaks_drop_for_feedback(int $id): void
{
    foreach (tweaks_list() as $tweak) {
        if ($tweak['kind'] === 'correct' && (int) ($tweak['payload']['feedback_id'] ?? 0) === $id) {
            tweak_close((int) $tweak['id'], 'dismissed');
        }
    }
}

function tweak_close(int $id, string $status): void
{
    db()->prepare('UPDATE tweaks SET status = ?, decided_at = ? WHERE id = ?')->execute([$status, now_iso(), $id]);
}

function tweak_add(string $kind, string $title, string $why, array $payload): void
{
    db()->prepare('INSERT INTO tweaks(kind, title, why, payload_json, created_at) VALUES(?, ?, ?, ?, ?)')
        ->execute([$kind, mb_substr($title, 0, 160), mb_substr($why, 0, 500), json_encode($payload, JSON_UNESCAPED_UNICODE), now_iso()]);
}

function tweak_scores(mixed $list, bool $negativeOnly = false): array
{
    $scores = [];
    foreach (array_slice(is_array($list) ? $list : [], 0, 5) as $entry) {
        if (!is_array($entry) || !is_numeric($entry['change'] ?? null)) {
            continue;
        }
        $tag = tag_normalise((string) ($entry['tag'] ?? ''));
        $change = max(-3.0, min(3.0, (float) $entry['change']));
        if ($tag !== '' && abs($change) >= 0.1 && (!$negativeOnly || $change < 0)) {
            $scores[$tag] = round($change, 1);
        }
    }
    return $scores;
}

function tweak_decide(int $id, bool $apply): string
{
    $stmt = db()->prepare("SELECT * FROM tweaks WHERE id = ? AND status IN ('open', 'kept')");
    $stmt->execute([$id]);
    $tweak = $stmt->fetch();
    if (!$tweak) {
        return 'That tweak has already been dealt with.';
    }
    if (!$apply) {
        tweak_close($id, 'dismissed');
        return 'Tweak dismissed.';
    }
    $payload = json_decode((string) $tweak['payload_json'], true) ?: [];
    switch ($tweak['kind']) {
        case 'scores':
            foreach ($payload['scores'] ?? [] as $tag => $change) {
                preference_bump((string) $tag, (float) $change);
            }
            break;
        case 'correct':
            $row = feedback_find((int) ($payload['feedback_id'] ?? 0));
            if (!$row) {
                tweak_close($id, 'dismissed');
                return 'That response is no longer there.';
            }
            feedback_relearn($row, (string) $row['decision'], (string) $row['reason'], $payload['scores'] ?? [], (string) ($payload['learned'] ?? $tweak['title']));
            break;
        case 'note':
            note_add((string) ($payload['note'] ?? ''));
            break;
        default:
            tweak_close($id, 'kept');
            return 'Kept in your list of changes to the scout.';
    }
    tweak_close($id, 'applied');
    return 'Tweak applied.';
}

function tweaks_unreviewed(): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM feedback WHERE id > ?');
    $stmt->execute([(int) setting_get('tweaks_reviewed_id', '0')]);
    return (int) $stmt->fetchColumn();
}

function tweak_job(): array
{
    return job_get('tweak_job');
}

function tweak_job_active(): bool
{
    return job_is_active(tweak_job());
}

/** Start a review in the background once enough new feedback has built up. */
function tweaks_maybe_review(bool $now = false): bool
{
    if (!claude_available() || tweak_job_active()) {
        return false;
    }
    if (!$now) {
        $waiting = tweaks_unreviewed();
        $recent = time() - (int) (tweak_job()['started'] ?? 0) < TWEAK_REVIEW_GAP;
        if ($waiting < TWEAK_REVIEW_EVERY || $recent) {
            return false;
        }
    }
    $id = job_queue('tweak_job');
    if ($id === null) {
        return false;
    }
    if (job_spawn('tweak_job', $id)) {
        return true;
    }
    if ($now) {
        @set_time_limit(120);
        tweaks_review_run($id);
        return true;
    }
    job_save('tweak_job', ['state' => 'failed'] + tweak_job());
    return false;
}

function tweaks_review_run(string $id): void
{
    job_run('tweak_job', $id, function (): array {
        $added = tweaks_review();
        if ($added === null) {
            job_log_failure('feedback review', (string) setting_get('last_claude_error', '') ?: 'Claude did not return a usable answer.');
        }
        return ['state' => $added === null ? 'failed' : 'done', 'added' => (int) $added];
    });
}

/** Ask Claude to look over the feedback for mistakes and patterns. */
function tweaks_review(): ?int
{
    $rows = array_slice(feedback_all(), 0, 60);
    if (!$rows) {
        return 0;
    }
    $latest = (int) $rows[0]['id'];
    $reviewed = (int) setting_get('tweaks_reviewed_id', '0');
    $feedback = [];
    foreach ($rows as $row) {
        $feedback[] = array_filter([
            'id' => (int) $row['id'],
            'new' => (int) $row['id'] > $reviewed ? true : null,
            'decision' => FEEDBACK_LABELS[$row['decision']] ?? $row['decision'],
            'item' => $row['title'],
            'brand' => $row['brand'],
            'colour' => catalog_colourway($row),
            'price' => $row['price'],
            'reason' => $row['reason'],
            'learned' => $row['interpretation'],
            'changed' => $row['weights'] ?: null,
            'could_not_interpret' => $row['unclear'] ? true : null,
        ], fn($v) => $v !== null && $v !== '');
    }
    $scores = [];
    foreach (preference_all_effective() as $pref) {
        if (abs($pref['score']) >= 0.3) {
            $scores[$pref['tag']] = round($pref['score'], 1);
        }
    }
    $earlier = array_map(fn($t) => $t['status'] . ': ' . $t['title'], db()->query('SELECT title, status FROM tweaks ORDER BY id DESC LIMIT 40')->fetchAll());

    $json = claude_json(
        'You audit a personal clothing scout that learns from feedback. Each response changes preference scores for traits, and those scores rank what is shown. '
        . 'Suggest up to 4 worthwhile tweaks for the shopper to approve. Look for: a response whose changed traits do not match its reason or that could not be interpreted; '
        . 'a trait marked down by accident or that the shopper usually likes; a clear pattern across several responses; a problem with how the scout itself works. '
        . 'Focus on responses marked new. Do not repeat earlier tweaks. Do not suggest something the scores already reflect. Return an empty list if nothing is worth changing. '
        . 'Return {"tweaks":[{"kind":"scores|correct|note|code","title":"short plain-English change","why":"one or two sentences citing the feedback",'
        . '"scores":[{"tag":"kind:value","change":1.0}],"feedback_id":0,"learned":"","note":""}]}. '
        . 'scores: adjust traits by change, between -3 and 3. '
        . 'correct: replace the traits for one "Not for me" response given by feedback_id, with negative changes and a one-sentence learned summary. '
        . 'note: a sentence in the shopper\'s own voice to add to their profile. '
        . 'code: a change to how the scout works that needs a developer; describe it in why. '
        . 'Tag kinds: ' . implode(', ', PREF_TAG_KINDS) . '. Use specific lowercase values likely to appear in product names. Write to the shopper as "you". Refer to items by name and never show their id numbers.',
        json_for_prompt([
            'profile' => profile_get(),
            'style' => style_get()['summary'] ?? '',
            'price_rule' => price_rule(),
            'preference_scores' => $scores,
            'feedback' => $feedback,
            'earlier_tweaks' => $earlier,
        ]),
        6000
    );
    if (!$json || !is_array($json['tweaks'] ?? null)) {
        return null;
    }

    $byId = array_column($rows, null, 'id');
    $added = 0;
    foreach (array_slice($json['tweaks'], 0, 4) as $tweak) {
        if (!is_array($tweak)) {
            continue;
        }
        $kind = (string) ($tweak['kind'] ?? '');
        $title = trim((string) ($tweak['title'] ?? ''));
        $why = trim(preg_replace('/\s*\(#?\d+\)/', '', (string) ($tweak['why'] ?? '')) ?? '');
        if ($title === '') {
            continue;
        }
        $payload = null;
        if ($kind === 'scores' && ($changes = tweak_scores($tweak['scores'] ?? null))) {
            $payload = ['scores' => $changes];
        } elseif ($kind === 'correct') {
            $row = $byId[(int) ($tweak['feedback_id'] ?? 0)] ?? null;
            $changes = tweak_scores($tweak['scores'] ?? null, true);
            if ($row && $row['decision'] === 'no' && $changes) {
                $payload = ['feedback_id' => (int) $row['id'], 'item' => (string) $row['title'], 'scores' => $changes,
                    'learned' => mb_substr(trim((string) ($tweak['learned'] ?? '')) ?: $title, 0, 240)];
            }
        } elseif ($kind === 'note' && ($note = trim((string) ($tweak['note'] ?? ''))) !== '') {
            $payload = ['note' => mb_substr($note, 0, 500)];
        } elseif ($kind === 'code' && $why !== '') {
            $payload = [];
        }
        if ($payload !== null) {
            tweak_add($kind, $title, $why, $payload);
            $added++;
        }
    }
    setting_set('tweaks_reviewed_id', (string) $latest);
    return $added;
}
