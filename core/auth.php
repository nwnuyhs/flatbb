<?php
/**
 * Authentication and permissions. Cookie based, no PHP sessions.
 *
 * Login cookie: fb_auth = "<uid>.<expires>.<hmac>" signed with the site secret and the
 * user's password hash, so changing the password invalidates every session.
 * CSRF: every state-changing POST must carry the token from csrf_token() (see check_csrf()).
 */

function secret(): string
{
    return (string)config('secret', '');
}

function uid(): int
{
    return (int)(me()['id'] ?? 0);
}

/** Current user row or null. Cached per request. */
function me(): ?array
{
    return request_cache('me', static function (): ?array {
        $raw = (string)($_COOKIE['fb_auth'] ?? '');
        if ($raw === '' || substr_count($raw, '.') !== 2) return null;
        [$id, $exp, $sig] = explode('.', $raw);
        if (!ctype_digit($id) || !ctype_digit($exp) || (int)$exp < now()) return null;
        $user = user_by_id((int)$id);
        if ($user === null || (int)$user['status'] !== 1) return null;
        if (!hash_equals(auth_signature((int)$id, (int)$exp, auth_key($user)), $sig)) return null;
        if (now() - (int)$user['last_seen'] > 300) {
            db_update('fb_users', ['last_seen' => now()], 'id=?', [(int)$id]);
        }
        return $user;
    });
}

function auth_signature(int $uid, int $exp, string $password_hash): string
{
    return hash_hmac('sha256', $uid . '.' . $exp . '.' . $password_hash, secret());
}

/**
 * Pending login: the password was right but a plugin asked for a second step (account.login_challenge). The user id
 * travels in a signed five-minute cookie; login_pending_user() gives the user back to the plugin that finishes the sign-in.
 */
function login_pending_set(array $user, bool $remember): void
{
    $exp = now() + 300;
    $r = $remember ? 1 : 0;
    app_cookie('fb_pending', (int)$user['id'] . '.' . $exp . '.' . $r . '.' . hash_hmac('sha256', (int)$user['id'] . '.' . $exp . '.' . $r . '.pending', secret() . auth_key($user)), $exp);
}

/** ['user' => row, 'remember' => bool] for a valid pending cookie, else null. */
function login_pending_user(): ?array
{
    $raw = (string)($_COOKIE['fb_pending'] ?? '');
    if (substr_count($raw, '.') !== 3) return null;
    [$id, $exp, $r, $sig] = explode('.', $raw);
    if (!ctype_digit($id) || !ctype_digit($exp) || (int)$exp < now()) return null;
    $user = user_by_id((int)$id);
    if ($user === null || (int)$user['status'] !== 1) return null;
    if (!hash_equals(hash_hmac('sha256', (int)$id . '.' . $exp . '.' . $r . '.pending', secret() . auth_key($user)), $sig)) return null;
    return ['user' => $user, 'remember' => $r === '1'];
}

function login_pending_clear(): void
{
    app_cookie('fb_pending', '', now() - 3600);
}

/** What a session signature is bound to: the password hash plus a per-user salt (changing either signs out every device). */
function auth_key(array $user): string
{
    return (string)$user['password'] . (string)($user['auth_salt'] ?? '');
}

/** Sign a user out on every device by rotating the salt; the password stays. Fires user.logout_everywhere. */
function user_logout_everywhere(int $id): void
{
    db_update('fb_users', ['auth_salt' => random_token(8)], 'id=?', [$id]);
    request_cache('users_full', null, true);
    request_cache('users', null, true); // the current request keeps its identity (me() is cached); every cookie fails from the next request on
    fire('user.logout_everywhere', ['user_id' => $id]);
}

function login_user(array $user, bool $remember = true): void
{
    $exp = now() + ($remember ? 86400 * 30 : 86400);
    app_cookie('fb_auth', $user['id'] . '.' . $exp . '.' . auth_signature((int)$user['id'], $exp, auth_key($user)), $exp);
    request_cache('me', null, true);
    request_cache('me', static fn(): array => $user);
}

function logout_user(): void
{
    app_cookie('fb_auth', '', now() - 3600);
    request_cache('me', null, true);
}

/** Visitor token cookie used as CSRF seed for guests and members alike. */
function visitor_token(): string
{
    $v = (string)($_COOKIE['fb_vt'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $v)) {
        $v = random_token(16);
        app_cookie('fb_vt', $v, now() + 86400 * 365);
    }
    return $v;
}

function csrf_token(): string
{
    return hash_hmac('sha256', 'csrf.' . visitor_token() . '.' . uid(), secret());
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . h(csrf_token()) . '">';
}

/** Verified once per request by dispatch() for every POST; handlers may still call it (no-op the second time). */
function check_csrf(): void
{
    static $ok = false;
    if ($ok) return;
    $token = (string)($_POST['_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($token === '' || !hash_equals(csrf_token(), $token)) {
        error_page(t('Your session expired. Please go back and try again.'), 419, t('Invalid token'));
    }
    $ok = true;
}

/** POST only + CSRF. */
function require_post(): void
{
    if (!is_post()) error_page(t('Method not allowed.'), 405);
    check_csrf();
}

function need_login(): array
{
    $me = me();
    if ($me === null) {
        if (is_ajax()) json_error(t('Please sign in first.'), 401);
        flash(t('Please sign in first.'), 'info');
        redirect(url('/login', ['back' => current_path()]));
    }
    return $me;
}

function need_admin(): array
{
    $me = need_login();
    if (!is_admin()) forbidden();
    return $me;
}

function need_mod(): array
{
    $me = need_login();
    if (!is_mod()) forbidden();
    return $me;
}

/* ---------------------------------------------------------------- groups */

function groups(): array
{
    return request_cache('groups', static function (): array {
        $out = [];
        foreach (all('SELECT * FROM fb_groups ORDER BY sort,id') as $g) {
            $g['permissions'] = json_decode_array($g['permissions'] ?? '');
            $out[(int)$g['id']] = $g;
        }
        return $out;
    }) ?? [];
}

function group_by_id(int $id): ?array
{
    return groups()[$id] ?? null;
}

function my_group(): ?array
{
    $me = me();
    return $me === null ? null : group_by_id((int)$me['group_id']);
}

function is_admin(): bool
{
    return (int)(my_group()['is_admin'] ?? 0) === 1;
}

function is_mod(): bool
{
    $g = my_group();
    return $g !== null && ((int)$g['is_admin'] === 1 || (int)$g['is_mod'] === 1);
}

/**
 * can('post'), can('reply'), can('upload'), can('edit_own'), can('delete_own'). The member's group decides, then plugins may
 * change the answer through the filter user.can (ctx: permission, user, group): a trust level that allows links, a time-out that
 * forbids replies. Guests have no permissions and admins always have every one; no plugin changes either.
 */
function can(string $permission): bool
{
    $g = my_group();
    if ($g === null) return false;
    if ((int)$g['is_admin'] === 1) return true;
    return (bool)hook('user.can', in_array($permission, $g['permissions'], true), ['permission' => $permission, 'user' => me(), 'group' => $g]);
}

/** Whether a member (not necessarily the visitor) may do something: the same rule as can(), with the member's own group. */
function user_can(array $user, string $permission): bool
{
    $g = group_by_id((int)($user['group_id'] ?? 0));
    if ($g === null) return false;
    if ((int)$g['is_admin'] === 1) return true;
    return (bool)hook('user.can', in_array($permission, $g['permissions'], true), ['permission' => $permission, 'user' => $user, 'group' => $g]);
}

/** The group a new sign-up joins: Admin → Settings → Registration, else Members. Never an administrator or moderator group. */
function register_group_id(): int
{
    $g = group_by_id((int)setting('register_group', '0'));
    if ($g !== null && (int)$g['is_admin'] === 0 && (int)$g['is_mod'] === 0) return (int)$g['id'];
    return (int)val("SELECT id FROM fb_groups WHERE slug='member'");
}

/** Choices for the "Group for new members" setting: 0 = Members, then every group that is neither admin nor moderator. */
function register_group_options(): array
{
    $out = ['0' => t('Members (default)')];
    foreach (groups() as $id => $g) if ((int)$g['is_admin'] === 0 && (int)$g['is_mod'] === 0 && $g['slug'] !== 'member') $out[(string)$id] = (string)$g['name'];
    return $out;
}

/** Group id list from a comma separated setting; empty means "everyone". */
function group_allowed(string $csv, bool $guest_ok = true): bool
{
    $csv = trim($csv);
    if ($csv === '') return $guest_ok || uid() > 0;
    if (is_admin()) return true;
    $me = me();
    if ($me === null) return false;
    return in_array((string)(int)$me['group_id'], array_map('trim', explode(',', $csv)), true);
}

/* ---------------------------------------------------------------- users */

/** Full user row (all columns). Cached per request under 'users_full'. */
function user_by_id(int $id): ?array
{
    if ($id <= 0) return null;
    $cache = request_cache('users_full') ?? [];
    if (array_key_exists($id, $cache)) return $cache[$id];
    $u = one('SELECT * FROM fb_users WHERE id=?', [$id]);
    users_cache_put([$id => $u], 'users_full');
    if ($u !== null) users_cache_put([$id => $u], 'users');
    return $u;
}

function user_by_name(string $name): ?array
{
    return one('SELECT * FROM fb_users WHERE username_lower=?', [mb_strtolower($name)]);
}

function users_cache_put(array $users, string $bucket = 'users'): void
{
    $cache = request_cache($bucket) ?? [];
    request_cache($bucket, null, true);
    $merged = $users + $cache;
    request_cache($bucket, static fn(): array => $merged);
}

/** Public user columns safe to render anywhere (no password/email). */
function user_public_columns(): string
{
    return 'id,username,display_name,avatar,group_id,post_count,topic_count,like_count,status,last_seen,created_at,points';
}

/**
 * A member's level as a number, 0 when no plugin keeps levels. The plugin that does answers the filter user.level (ctx: user);
 * others (badges, gated topics) read it here instead of calling that plugin. Runs inside lists: the answer must not query.
 */
function user_level(array $user): int
{
    return max(0, (int)hook('user.level', 0, ['user' => $user]));
}

/** Batch-load users (public columns) for a list of ids, keyed by id. Never call in a loop. */
function users_by_ids(array $ids): array
{
    $cache = request_cache('users') ?? [];
    $missing = array_values(array_filter(array_unique(array_map('intval', $ids)), static fn(int $id): bool => $id > 0 && !array_key_exists($id, $cache)));
    if ($missing !== []) {
        $rows = rows_by_ids('fb_users', $missing, user_public_columns());
        foreach ($missing as $id) $rows[$id] ??= null;
        users_cache_put($rows);
        $cache = request_cache('users') ?? [];
    }
    $out = [];
    foreach ($ids as $id) if (!empty($cache[(int)$id])) $out[(int)$id] = $cache[(int)$id];
    return $out;
}

/**
 * The author of a post, from users already loaded with users_by_ids(): the member; for a post written without an account
 * (user_id 0, a guest-comments plugin) the guest a plugin names through the post.author filter, as a user row with id 0
 * that avatar() and user_link() show without a profile link; null when neither. No database access: lists call it per row.
 */
function post_author(array $post, array $users): ?array
{
    $uid = (int)($post['user_id'] ?? 0);
    if ($uid > 0) return $users[$uid] ?? null;
    $g = hook_has('post.author') ? hook('post.author', null, ['post' => $post]) : null;
    if (!is_array($g) || trim((string)($g['username'] ?? $g['display_name'] ?? '')) === '') return null;
    return ['id' => 0, 'username' => (string)($g['username'] ?? $g['display_name']), 'display_name' => (string)($g['display_name'] ?? ''), 'avatar' => (string)($g['avatar'] ?? ''),
        'group_id' => 0, 'post_count' => 0, 'topic_count' => 0, 'like_count' => 0, 'status' => 1, 'last_seen' => 0, 'created_at' => (int)($post['created_at'] ?? 0), 'points' => 0, 'guest' => true];
}

/** Whether a user row is a guest author from post_author() (no account, no profile page). */
function user_is_guest(?array $user): bool
{
    return $user !== null && (int)($user['id'] ?? -1) === 0;
}

/**
 * Recount members' topics, replies and likes received from the rows themselves (one statement for any number of members).
 * Call after anything hides, restores or removes posts; Admin → Tools → Recalculate counters runs the same for everyone.
 */
function users_refresh_counts(array $ids): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    if ($ids === []) return;
    q('UPDATE fb_users SET topic_count=(SELECT COUNT(*) FROM fb_topics t WHERE t.user_id=fb_users.id AND t.is_deleted=0),'
        . ' post_count=(SELECT COUNT(*) FROM fb_posts p WHERE p.user_id=fb_users.id AND p.is_deleted=0 AND p.floor>0),'
        . ' like_count=(SELECT COUNT(*) FROM fb_likes l JOIN fb_posts p ON p.id=l.post_id WHERE p.user_id=fb_users.id) WHERE id IN (' . sql_marks(count($ids)) . ')', $ids);
    request_cache('users', null, true);
    request_cache('users_full', null, true);
    request_cache('me', null, true);
}

/** Username length rule from the settings: [min, max] (letters, numbers, dot, dash, underscore; the first character a letter or digit). */
function username_rule(): array
{
    $min = max(1, min(40, (int)setting('username_min', '2')));
    $max = max($min, min(40, (int)setting('username_max', '30')));
    return [$min, $max];
}

function username_valid(string $name): bool
{
    [$min, $max] = username_rule();
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{' . ($min - 1) . ',' . ($max - 1) . '}$/', $name);
}

/** The message for a username that breaks the rule. */
function username_rule_text(): string
{
    [$min, $max] = username_rule();
    return t('Username must be %1$d-%2$d characters: letters, numbers, dot, dash or underscore.', $min, $max);
}

/** Shortest password the settings allow. */
function password_min(): int
{
    return max(4, min(64, (int)setting('password_min', '8')));
}

/** '' when the password is long enough, else the message. */
function password_check(string $pass): string
{
    return strlen($pass) < password_min() ? t('Password must be at least %d characters.', password_min()) : '';
}

/**
 * Change a username: same rules as registration, the old name is kept so /u/<old name> redirects, caches are cleared and
 * user.after_rename fires. Returns '' on success or the error message to show. $by is the acting user (admin or self).
 */
function user_rename(array $user, string $new, int $by = 0): string
{
    $new = trim($new);
    if ($new === (string)$user['username']) return t('That is already the username.');
    if (!username_valid($new)) return username_rule_text();
    $taken = user_by_name($new);
    if ($taken !== null && (int)$taken['id'] !== (int)$user['id']) return t('That username is already taken.');
    $former = user_former_names($user);
    $former[] = ['name' => (string)$user['username'], 'at' => now()];
    db_update('fb_users', ['username' => $new, 'username_lower' => mb_strtolower($new), 'former_names' => json_encode_value(array_slice($former, -10))], 'id=?', [(int)$user['id']]);
    request_cache('users_full', null, true);
    request_cache('users', null, true);
    request_cache('me', null, true);
    save_settings(['stats_cache' => '']); // the Newest members card caches usernames for five minutes
    fire('user.after_rename', ['user_id' => (int)$user['id'], 'old' => (string)$user['username'], 'new' => $new, 'by' => $by]);
    return '';
}

/* ---------------------------------------------------------------- display names */

/** Whether members may have a display name (Settings → Registration). While off, every name shows as the username. */
function display_names_on(): bool
{
    return setting('display_names', '0') === '1';
}

/** A display name as it is stored: invisible and control characters removed, spaces collapsed. '' clears it. */
function display_name_clean(string $name): string
{
    $name = preg_replace('/\p{C}+/u', '', $name) ?? '';
    return trim(preg_replace('/\s+/u', ' ', $name) ?? '');
}

/** '' when $name (cleaned) may be the display name of $user, else why not: at most 30 characters, nobody else's username. */
function display_name_check(array $user, string $name): string
{
    if ($name === '') return '';
    if (mb_strlen($name) > 30) return t('A display name has at most %d characters.', 30);
    // a name, not an advert: no web addresses (a link belongs in the profile's website field)
    if (preg_match('~https?://|www\.|\.(com|net|org|ir|cn|ru|io|info|xyz|top|site|online|shop|vip|cc|me)\b~iu', $name) === 1) return t('A display name cannot be a web address.');
    $other = user_by_name($name);
    if ($other !== null && (int)$other['id'] !== (int)$user['id']) return t('That is the username of another member.');
    return '';
}

/**
 * Set a member's display name ('' clears it; the same as the username clears it too). Returns '' or the error to show.
 * The profile address, sign-in and @mentions keep using the username.
 */
function display_name_set(array $user, string $name): string
{
    $name = display_name_clean($name);
    if (mb_strtolower($name) === mb_strtolower((string)$user['username'])) $name = '';
    $err = display_name_check($user, $name);
    if ($err !== '') return $err;
    if ($name === (string)($user['display_name'] ?? '')) return '';
    db_update('fb_users', ['display_name' => $name], 'id=?', [(int)$user['id']]);
    request_cache('users_full', null, true);
    request_cache('users', null, true);
    request_cache('me', null, true);
    save_settings(['stats_cache' => '']); // the Newest members card caches names for five minutes
    return '';
}

/** Previous usernames of a user, oldest first: [['name' => ..., 'at' => unix], ...]. */
function user_former_names(array $user): array
{
    return array_values(array_filter(json_decode_array((string)($user['former_names'] ?? '')), static fn($f): bool => is_array($f) && isset($f['name'])));
}

/** The user who used to have this name (old profile links redirect to the current name). */
function user_by_former_name(string $name): ?array
{
    if (!username_valid($name)) return null;
    // usernames are ASCII-only, so LIKE is case-insensitive on both engines; the quotes make it an exact JSON value match
    foreach (all("SELECT * FROM fb_users WHERE former_names LIKE ? ESCAPE '!' ORDER BY id ASC LIMIT 5", [db_like('"name":"' . $name . '"')]) as $u) {
        foreach (user_former_names($u) as $f) if (strcasecmp((string)$f['name'], $name) === 0) return $u;
    }
    return null;
}

function user_create(string $username, string $email, string $password, int $group_id = 0): int
{
    if ($group_id <= 0) $group_id = register_group_id();
    save_settings(['stats_cache' => '']); // Statistics and Newest members cards cache for five minutes
    return db_insert('fb_users', [
        'username' => $username,
        'username_lower' => mb_strtolower($username),
        'email' => mb_strtolower($email),
        'password' => password_hash($password, PASSWORD_DEFAULT),
        'group_id' => $group_id,
        'status' => 1,
        'created_at' => now(),
        'created_ip' => client_ip(),
        'last_seen' => now(),
        'prefs' => '{}',
    ]);
}

function user_url(array|string $user): string
{
    return url('/u/' . rawurlencode(is_array($user) ? (string)$user['username'] : $user));
}

/** Rate limit helper: returns seconds the user must still wait before posting. */
function post_wait_seconds(array $user): int
{
    if (is_mod()) return 0;
    $interval = (int)setting('post_interval', '15');
    $wait = (int)$user['last_post_at'] + $interval - now();
    return max(0, $wait);
}

/**
 * When this member may post again: ['until' => unix seconds, 'seconds' => how many are left, 'reason' => 'interval'|'new_user', 'message' => what to tell them].
 * An empty array means right now. Moderators are never held back.
 */
function post_hold(array $user): array
{
    if (is_mod()) return [];
    if (($wait = post_wait_seconds($user)) > 0) {
        return ['until' => now() + $wait, 'seconds' => $wait, 'reason' => 'interval', 'message' => t('You post quickly! You can post again in %s.', human_wait($wait))];
    }
    if (!new_user_limited($user)) return [];
    $until = (int)$user['created_at'] + max(0, (int)setting('new_user_limit_hours', '24')) * 3600;
    $left = max(0, $until - now());
    return ['until' => $until, 'seconds' => $left, 'reason' => 'new_user',
        'message' => t('New accounts may post %d times on the first day. You can post again in %s.', max(0, (int)setting('new_user_max_posts', '5')), human_wait($left))];
}

/** A waiting time in words: "12 seconds", "3 minutes", "2 hours 5 minutes". */
function human_wait(int $seconds): string
{
    if ($seconds < 60) return t('%d seconds', max(1, $seconds));
    if ($seconds < 3600) return t('%d minutes', (int)ceil($seconds / 60));
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    return $m > 0 ? t('%d hours %d minutes', $h, $m) : t('%d hours', $h);
}

function new_user_limited(array $user): bool
{
    if (is_mod()) return false;
    $hours = (int)setting('new_user_limit_hours', '24');
    $max = (int)setting('new_user_max_posts', '5');
    if ($hours <= 0 || $max <= 0) return false;
    return now() - (int)$user['created_at'] < $hours * 3600 && ((int)$user['post_count'] + (int)$user['topic_count']) >= $max;
}
