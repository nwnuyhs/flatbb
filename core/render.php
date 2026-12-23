<?php
/**
 * Rendering: views, the page shell, and small HTML helpers.
 *
 * view('topic_list', $vars)   -> renders app/views/topic_list.php with $vars extracted (or the active theme's copy, core/theme.php)
 * page($title, $main, $opts)  -> full three-column page (see app/views/layout.php)
 *   $opts: left (html|null=default nav|false=hidden), right (html|null=default cards|false=hidden),
 *          class, description, canonical, robots, breadcrumbs (array of [label,url]), head (extra html),
 *          top (html at the top of the main column, above breadcrumbs: the category bar on list pages)
 */

function view(string $view, array $vars = []): string
{
    $theme = theme_view_file($view); // the active theme's copy (plugins/<id>/views/<name>.php), see core/theme.php
    if ($theme !== '') {
        try {
            return view_render($theme, $vars);
        } catch (Throwable $e) {
            theme_view_failed($view, $theme, $e); // a broken theme template never breaks the page: the core template renders instead
        }
    }
    $file = VIEW_DIR . '/' . $view . '.php';
    if (!is_file($file)) throw new RuntimeException('View not found: ' . $view);
    return view_render($file, $vars);
}

/** Include one template file with $vars extracted and return its output (buffers are unwound when it throws). */
function view_render(string $__file, array $__vars): string
{
    extract($__vars, EXTR_SKIP);
    $__level = ob_get_level();
    ob_start();
    try {
        include $__file;
    } catch (Throwable $__e) {
        while (ob_get_level() > $__level) ob_end_clean();
        throw $__e;
    }
    return (string)ob_get_clean();
}

function page(string $title, string $main, array $opts = []): never
{
    // title_full: the complete <title> text when a plugin composes it (SEO templates); empty = the layout's own "title - site"
    // wide: with both side columns off (left/right false) the page uses the whole container instead of a 900px reading width
    $opts += ['left' => null, 'right' => null, 'class' => '', 'description' => '', 'canonical' => '', 'robots' => '', 'breadcrumbs' => [], 'head' => '', 'top' => '', 'title_full' => '', 'wide' => false];
    $opts = hook('page.options', $opts, ['title' => $title]);
    if ($opts['wide']) $opts['class'] = trim($opts['class'] . ' page-wide');
    if ($opts['left'] === null) $opts['left'] = view('sidebar_left', []);
    if ($opts['right'] === null) $opts['right'] = view('sidebar_right', ['cards' => sidebar_cards_default()]);
    $html = view('layout', ['title' => $title, 'main' => $main] + $opts);
    $html = (string)hook('page.before_output', $html, ['title' => $title]);
    $html = theme_preview_inject($html); // the "Previewing theme" bar of an admin, whatever the layout template looks like
    header('Content-Type: text/html; charset=utf-8');
    echo $html;
    exit;
}

/** Whether the member card in this right column carries New Topic: the body gets .card-me-new so the list's own button is hidden from the first paint (CSS :has() only matches once the column has arrived, so the button showed and jumped). */
function layout_card_has_new(string $right): bool
{
    $at = strpos($right, 'class="card card-me ');
    if ($at === false) return false;
    $end = strpos($right, '</section>', $at);
    return str_contains($end === false ? substr($right, $at) : substr($right, $at, $end - $at), 'data-action="new"');
}

/** Default right-column cards; plugins add through region.sidebar.right.cards. */
function sidebar_cards_default(): array
{
    $core = layout_core_items('sidebar.right.cards'); // the default weights: account first, statistics last; Admin → Widgets overrides
    $tags = request_cache('top_tags', static fn(): array => all('SELECT name,slug,topic_count FROM fb_tags WHERE topic_count>0 ORDER BY topic_count DESC LIMIT 16')) ?? [];
    $views = ['user' => view('card_user', ['me' => me()]), 'stats' => view('card_stats', ['stats' => site_stats()]), 'newest' => view('card_newest', ['users' => site_stats()['newest_users'] ?? []]), 'tags' => view('card_tags', ['tags' => $tags])];
    $cards = [];
    foreach ($views as $id => $html) $cards[$id] = ['html' => $html, 'weight' => (int)($core[$id]['weight'] ?? 0)];
    return region_list('sidebar.right.cards', $cards);
}

/**
 * Lightweight inline slot for positions rendered inside loops (topic rows, posts).
 * Runs the hook "region.<name>" but skips admin HTML blocks and uses a <span>.
 * Hook callbacks here must not query the database (see docs/PLUGIN.md, N+1 rule).
 */
function slot(string $name, array $ctx = [], string $default = ''): string
{
    $html = (string)hook('region.' . $name, $default, $ctx);
    if ($html === '') return '<span data-slot="' . h($name) . '"></span>';
    return '<span class="slot" data-slot="' . h($name) . '">' . $html . '</span>';
}

function site_stats(): array
{
    return request_cache('site_stats', static function (): array {
        $cached = json_decode_array(setting('stats_cache', ''));
        if (!empty($cached['at']) && now() - (int)$cached['at'] < 300) return $cached;
        $s = [
            'topics' => (int)val('SELECT COUNT(*) FROM fb_topics WHERE is_deleted=0'),
            'posts' => (int)val('SELECT COUNT(*) FROM fb_posts WHERE is_deleted=0 AND floor>0'),
            'users' => (int)val('SELECT COUNT(*) FROM fb_users'),
            'online' => (int)val('SELECT COUNT(*) FROM fb_users WHERE last_seen>?', [now() - 900]),
            // newest first, for the "Newest members" sidebar card; last_seen lets avatar() show the online dot (as fresh as this 5-minute cache)
            'newest_users' => q('SELECT id, username, display_name, avatar, group_id, status, last_seen FROM fb_users ORDER BY id DESC LIMIT 8')->fetchAll(PDO::FETCH_ASSOC),
            'newest' => '',
            'at' => now(),
        ];
        $s['newest'] = (string)($s['newest_users'][0]['username'] ?? ''); // kept for plugins that read the old key
        save_settings(['stats_cache' => json_encode_value($s)]);
        return $s;
    }) ?? [];
}

/** A member's bio as HTML: escaped plain text (no markdown) with @mentions linked to the profiles. */
function bio_html(string $bio): string
{
    $safe = h($bio);
    return preg_replace_callback('/(?<![\w\/])@([A-Za-z0-9][A-Za-z0-9_.-]{1,29})\b/', static fn(array $m): string => '<a class="mention" href="' . h(user_url($m[1])) . '">@' . $m[1] . '</a>', $safe) ?? $safe;
}

function card(string $title, string $body, string $class = '', string $extra = ''): string
{
    return '<section class="card ' . h($class) . '">' . ($title !== '' ? '<header class="card-head"><h3>' . h($title) . '</h3>' . $extra . '</header>' : '') . '<div class="card-body">' . $body . '</div></section>';
}

/** Default logo mark (rounded square, F + dot). Fill follows --brand; assets/favicon.svg is the same drawing. */
function logo_mark(int $size = 28, string $class = ''): string
{
    return '<svg class="logo-mark' . ($class !== '' ? ' ' . h($class) : '') . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 64 64" aria-hidden="true">'
        . '<rect width="64" height="64" rx="16" fill="var(--brand, #e7672e)"/>'
        . '<path d="M21 13h27a5 5 0 0 1 0 10H26v4h14a5 5 0 0 1 0 10H26v9a5 5 0 0 1-10 0V18a5 5 0 0 1 5-5z" fill="#fff"/>'
        . '<circle cx="43" cy="45" r="5.5" fill="#fff"/></svg>';
}

/**
 * How the header shows the site (Admin → Settings → General → Logo): icon (the icon and the site name), image (the
 * uploaded logo) or name (the name alone). Unset, a site with an uploaded logo keeps showing it; "image" without an
 * uploaded logo falls back to the icon.
 */
function logo_style(): string
{
    $style = setting('logo_style', '');
    if ($style === 'image' && setting('site_logo') === '') return 'icon';
    if (in_array($style, ['icon', 'image', 'name'], true)) return $style;
    return setting('site_logo') !== '' ? 'image' : 'icon';
}

/** The site's icon: the uploaded square icon, or the default mark. */
function site_icon_html(int $size = 28): string
{
    $icon = setting('site_icon');
    return $icon !== '' ? '<img class="logo-icon" src="' . h(upload_url($icon)) . '" width="' . $size . '" height="' . $size . '" alt="">' : logo_mark($size);
}

/**
 * The header's link home in the chosen style. The full logo swaps to its dark version on dark themes, and on phones
 * gives way to the icon when there is one; the name next to the icon hides on phones unless the admin keeps it.
 */
function site_logo_html(): string
{
    $site = h(setting('site_name'));
    $style = logo_style();
    $cls = 'logo logo-' . $style;
    if ($style === 'image') {
        $dark = setting('site_logo_dark');
        $inner = '<img class="logo-img' . ($dark !== '' ? ' has-dark' : '') . '" src="' . h(upload_url(setting('site_logo'))) . '" alt="' . $site . '">'
            . ($dark !== '' ? '<img class="logo-img-dark" src="' . h(upload_url($dark)) . '" alt="' . $site . '">' : '');
        if (setting('site_icon') !== '') {
            $inner .= '<span class="logo-phone">' . site_icon_html() . '</span>';
            $cls .= ' has-phone';
        }
    } elseif ($style === 'name') {
        $inner = '<span class="logo-text">' . $site . '</span>';
    } else {
        $inner = site_icon_html() . '<span class="logo-text' . (setting('logo_phone_name', '0') === '1' ? ' keep' : '') . '">' . $site . '</span>';
    }
    return '<a class="' . $cls . '" href="' . h(url('/')) . '">' . $inner . '</a>';
}

/**
 * A picture setting: the picture (or $opts['empty'], a placeholder), Upload / Replace and Remove. With $opts['action']
 * (a URL answering field_action()) a picked file is saved at once and Remove acts at once with an Undo; without
 * JavaScript the file goes with the form and a Remove box does the rest ($name . '_remove').
 * $opts: action, accept (extensions), label (for the toasts), empty (placeholder HTML), wide, url (the picture's own URL
 * when $value is not an upload path), attr (extra attributes for the file input).
 */
function image_field(string $name, string $value, array $opts = []): string
{
    $empty = (string)($opts['empty'] ?? icon('image'));
    $url = (string)($opts['url'] ?? ($value !== '' ? upload_url($value) : ''));
    $accept = implode(',', array_map(static fn(string $e): string => '.' . $e, (array)($opts['accept'] ?? ['png', 'jpg', 'jpeg', 'webp', 'gif'])));
    $attr = ['type' => 'file', 'accept' => $accept] + (array)($opts['attr'] ?? []);
    return '<div class="image-field' . (!empty($opts['wide']) ? ' wide' : '') . (!empty($opts['round']) ? ' round' : '') . ($url === '' ? ' is-empty' : '') . '" data-image-field data-name="' . h($name) . '"'
        . (!empty($opts['action']) ? ' data-action="' . h((string)$opts['action']) . '"' : '') . '>'
        . '<template>' . $empty . '</template><span class="image-field-thumb">' . ($url !== '' ? '<img src="' . h($url) . '" alt="">' : $empty) . '</span>'
        . '<span class="image-field-btns"><label class="btn btn-sm">' . icon('upload') . '<span class="if-upload">' . t('Upload') . '</span><span class="if-replace">' . t('Replace') . '</span>' . input($name, '', $attr + ['class' => 'image-field-input']) . '</label>'
        . '<button type="button" class="btn btn-sm btn-ghost danger if-remove" data-field-remove>' . icon('trash') . t('Remove') . '</button>'
        . ($url !== '' ? '<noscript>' . checkbox($name . '_remove', false, t('Remove')) . '</noscript>' : '') . '</span></div>';
}

/**
 * A saved key: "Saved · ends in …ab12" with Change and Remove (at once, with an Undo, through $opts['action']), or the
 * input when none is saved or Change was pressed. A new key goes with the form's Save; empty keeps the saved one.
 */
function secret_field(string $name, string $saved, array $opts = []): string
{
    $tail = strlen($saved) >= 12 ? t('Saved · ends in …%s', substr($saved, -4)) : t('Saved');
    return '<div class="secret-field' . ($saved === '' ? ' is-empty' : '') . '" data-secret-field data-name="' . h($name) . '"' . (!empty($opts['action']) ? ' data-action="' . h((string)$opts['action']) . '"' : '') . '>'
        . '<div class="secret-saved"><span class="secret-dot"></span><span>' . h($tail) . '</span><span class="secret-btns"><button type="button" class="btn btn-sm" data-secret-change>' . icon('edit') . t('Change') . '</button>'
        . '<button type="button" class="btn btn-sm btn-ghost danger" data-field-remove>' . icon('trash') . t('Remove') . '</button></span></div>'
        . '<div class="secret-input">' . input($name, '', ['type' => 'password', 'autocomplete' => 'new-password', 'placeholder' => (string)($opts['placeholder'] ?? '')]) . '<button type="button" class="btn btn-sm btn-ghost" data-secret-cancel>' . t('Cancel') . '</button></div>'
        . ($saved !== '' ? '<noscript>' . checkbox($name . '_clear', false, t('Remove the saved key')) . '</noscript>' : '') . '</div>';
}

/**
 * The server half of image_field() / secret_field(): POST do = upload (the file in "file") | remove | restore. $store
 * writes the new value ('' removes); $upload returns the stored path of the uploaded file (RuntimeException: its message
 * is shown); $scope keys the Undo. Answers JSON: ok, message, url (pictures).
 */
function field_action(string $scope, string $current, callable $store, ?callable $upload, string $label): never
{
    $url = static fn(string $v): string => $upload !== null && $v !== '' ? upload_url($v) : '';
    switch (post_str('do', 10)) {
        case 'upload':
            if ($upload === null) json_error(t('Request failed.'));
            try { $value = (string)$upload(); } catch (RuntimeException $e) { json_error($e->getMessage()); }
            $store($value);
            json_ok(['url' => $url($value), 'message' => t('%s saved.', $label)]);
        case 'remove':
            if ($current === '') json_error(t('There is nothing to remove.'));
            undo_keep($scope, $current);
            $store('');
            json_ok(['message' => t('%s removed.', $label), 'undo' => true]);
        case 'restore':
            $old = undo_take($scope);
            if ($old === null || $old === '') json_error(t('It is too late to undo.'));
            $store($old);
            json_ok(['url' => $url($old), 'message' => t('%s restored.', $label)]);
    }
    json_error(t('Request failed.'));
}

/** field_action() for a member's avatar: $user's picture, saved or removed at once; the letter avatar when empty. */
function avatar_field_action(array $user): never
{
    $id = (int)$user['id'];
    field_action('avatar:' . $id, (string)$user['avatar'], static function (string $v) use ($id): void {
        db_update('fb_users', ['avatar' => $v], 'id=?', [$id]);
        fire('user.after_save', ['user_id' => $id]);
    }, static function () use ($id): string {
        $f = (array)($_FILES['file'] ?? []);
        if ((int)($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException(t('No file received or the file is too large.'));
        if ((int)$f['size'] > 4 * 1048576) throw new RuntimeException(t('Avatar must be smaller than 4 MB.'));
        return avatar_store($id, (string)$f['tmp_name']);
    }, t('Avatar'));
}

/** The avatar as an image_field(): round, the letter avatar as its placeholder. */
function avatar_field(array $user, string $action, int $size = 96): string
{
    return image_field('avatar', (string)$user['avatar'], ['action' => $action, 'label' => t('Avatar'), 'accept' => ['jpg', 'jpeg', 'png', 'webp', 'gif'], 'round' => true, 'empty' => avatar(['avatar' => ''] + $user, $size, false, false)]);
}

/**
 * The editor's own toolbar buttons (id => icon, title, cmd), with sep1 / sep2 between the groups. $upload: the picture button
 * uploads. Admin → Widgets → Editor lists the same ids, together with what plugins add to region.composer.toolbar.
 */
function editor_buttons(bool $upload = true): array
{
    $groups = [
        ['bold' => ['icon' => 'bold', 'title' => t('Bold'), 'cmd' => 'bold'], 'italic' => ['icon' => 'italic', 'title' => t('Italic'), 'cmd' => 'italic'], 'strike' => ['icon' => 'strike', 'title' => t('Strikethrough'), 'cmd' => 'strike'], 'heading' => ['icon' => 'heading', 'title' => t('Heading'), 'cmd' => 'heading'], 'quote' => ['icon' => 'quote', 'title' => t('Quote'), 'cmd' => 'quote']],
        ['code' => ['icon' => 'code', 'title' => t('Inline code'), 'cmd' => 'code'], 'code_block' => ['icon' => 'terminal', 'title' => t('Code block'), 'cmd' => 'code_block'], 'ul' => ['icon' => 'list', 'title' => t('Bullet list'), 'cmd' => 'ul'], 'ol' => ['icon' => 'list-ol', 'title' => t('Numbered list'), 'cmd' => 'ol']],
        ['link' => ['icon' => 'link', 'title' => t('Link'), 'cmd' => 'link'], 'image' => ['icon' => 'image', 'title' => $upload ? t('Upload image or file') : t('Image'), 'cmd' => $upload ? 'upload' : 'image'], 'table' => ['icon' => 'table', 'title' => t('Table'), 'cmd' => 'table'], 'hr' => ['icon' => 'minus', 'title' => t('Horizontal rule'), 'cmd' => 'hr']],
    ];
    $buttons = [];
    foreach ($groups as $i => $g) {
        if ($i > 0) $buttons['sep' . $i] = ['label' => t('Separator'), 'html' => '<span class="tb-sep"></span>'];
        $buttons += $g;
    }
    return $buttons;
}

/** A separator with nothing before or after it, or next to another one, is dropped (buttons may be switched off or reordered). */
function editor_trim_separators(array $buttons): array
{
    $out = [];
    $sep = null;
    foreach ($buttons as $id => $b) {
        if (preg_match('/^sep\d+$/', (string)$id)) { if ($out !== []) $sep = [$id, $b]; continue; }
        if ($sep !== null) $out[$sep[0]] = $sep[1];
        $sep = null;
        $out[$id] = $b;
    }
    return $out;
}

/** Inline SVG icon (24x24, currentColor). Plugins can add icons via hook icon.paths. */
/**
 * Address of a core asset (app.css, app.js) with a version that changes whenever the file's content changes, so browsers
 * and proxies fetch a re-uploaded file: FLATBB_VERSION, a short hash of the file, and the stamp Tools -> Clear cache sets.
 */
function asset_url(string $file): string
{
    $path = ROOT . '/assets/' . $file;
    $hash = is_file($path) ? substr((string)md5_file($path), 0, 10) : '0';
    $stamp = setting('assets_ver', '');
    return base_path() . '/assets/' . $file . '?v=' . FLATBB_VERSION . '.' . $hash . ($stamp !== '' ? '.' . $stamp : '');
}

function icon(string $name, string $class = ''): string
{
    $paths = icon_set();
    $p = $paths[$name] ?? $paths['circle'];
    return '<svg class="icon icon-' . h($name) . ($class !== '' ? ' ' . h($class) : '') . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

function icon_paths(): array
{
    return [
        'circle' => '<circle cx="12" cy="12" r="9"/>',
        'grip' => '<circle cx="9" cy="6" r="1"/><circle cx="15" cy="6" r="1"/><circle cx="9" cy="12" r="1"/><circle cx="15" cy="12" r="1"/><circle cx="9" cy="18" r="1"/><circle cx="15" cy="18" r="1"/>',
        'home' => '<path d="M3 11l9-8 9 8v9a2 2 0 0 1-2 2h-4v-7H9v7H5a2 2 0 0 1-2-2z"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'chevron-up' => '<path d="m6 15 6-6 6 6"/>',
        'chevron-down' => '<path d="m6 9 6 6 6-6"/>',
        'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a13.5 13.5 0 0 1 0 18M12 3a13.5 13.5 0 0 0 0 18"/>',
        'flame' => '<path d="M12 22c4.4 0 7-3 7-7 0-3-1.5-5-3-7-.5 2-1.5 3-2.5 3.5C13 9 12 6 12 2 8 5 5 9 5 15c0 4 2.6 7 7 7z"/>',
        'dot' => '<circle cx="12" cy="12" r="4" fill="currentColor" stroke="none"/>',
        'folder' => '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
        'tag' => '<path d="M20 12l-8 8-9-9V3h8z"/><circle cx="7.5" cy="7.5" r="1.5"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.5-4.5"/>',
        'bell' => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'users' => '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0"/><path d="M16 4a4 4 0 0 1 0 8"/><path d="M22 21a7 7 0 0 0-5-6.7"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'reply' => '<path d="M9 17l-5-5 5-5"/><path d="M20 18v-2a4 4 0 0 0-4-4H4"/>',
        'eye' => '<path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/>',
        'coin' => '<ellipse cx="12" cy="6" rx="8" ry="3"/><path d="M4 6v4c0 1.66 3.58 3 8 3s8-1.34 8-3V6"/><path d="M4 10v4c0 1.66 3.58 3 8 3s8-1.34 8-3v-4"/><path d="M4 14v4c0 1.66 3.58 3 8 3s8-1.34 8-3v-4"/>',
        'eye-off' => '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24M1 1l22 22"/>',
        'heart' => '<path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1-1.1a5.5 5.5 0 0 0-7.8 7.8l8.8 8.8 8.8-8.8a5.5 5.5 0 0 0 0-7.8z"/>',
        'bookmark' => '<path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/>',
        'pin' => '<path d="M12 17v5"/><path d="M9 3h6l-1 7 3 3H7l3-3z"/>',
        'lock' => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'edit' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
        'trash' => '<path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/>',
        'more' => '<circle cx="5" cy="12" r="1.5" fill="currentColor"/><circle cx="12" cy="12" r="1.5" fill="currentColor"/><circle cx="19" cy="12" r="1.5" fill="currentColor"/>',
        'menu' => '<path d="M3 6h18M3 12h18M3 18h18"/>',
        'x' => '<path d="M18 6L6 18M6 6l12 12"/>',
        'check' => '<path d="M20 6L9 17l-5-5"/>',
        'chevron-down' => '<path d="M6 9l6 6 6-6"/>',
        'chevron-left' => '<path d="M15 18l-6-6 6-6"/>',
        'chevron-right' => '<path d="M9 18l6-6-6-6"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/>',
        'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
        'moon' => '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
        'link' => '<path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/>',
        'image' => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/>',
        'bold' => '<path d="M6 4h8a4 4 0 0 1 0 8H6z"/><path d="M6 12h9a4 4 0 0 1 0 8H6z"/>',
        'italic' => '<path d="M19 4h-9M14 20H5M15 4L9 20"/>',
        'code' => '<path d="M16 18l6-6-6-6M8 6l-6 6 6 6"/>',
        'quote' => '<path d="M3 21c3 0 7-1 7-8V5H3v8h4c0 4-1 5-4 5z"/><path d="M14 21c3 0 7-1 7-8V5h-7v8h4c0 4-1 5-4 5z"/>',
        'list' => '<path d="M8 6h13M8 12h13M8 18h13"/><circle cx="4" cy="6" r="1" fill="currentColor"/><circle cx="4" cy="12" r="1" fill="currentColor"/><circle cx="4" cy="18" r="1" fill="currentColor"/>',
        'upload' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M17 8l-5-5-5 5"/><path d="M12 3v12"/>',
        'puzzle' => '<path d="M14 3a2 2 0 0 1 2 2v2h2a2 2 0 0 1 2 2v3h-1.5a1.5 1.5 0 0 0 0 3H20v3a2 2 0 0 1-2 2h-3v-1.5a1.5 1.5 0 0 0-3 0V20H9a2 2 0 0 1-2-2v-3H5.5a1.5 1.5 0 0 1 0-3H7V9a2 2 0 0 1 2-2h3V5a2 2 0 0 1 2-2z"/>',
        'layout' => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 21V9"/>',
        'palette' => '<path d="M12 22a10 10 0 1 1 10-10c0 2.8-2.2 4.5-4.5 4.5H15a2 2 0 0 0-1.5 3.3A1.4 1.4 0 0 1 12 22z"/><circle cx="7.5" cy="10.5" r="1"/><circle cx="10.5" cy="6.5" r="1"/><circle cx="15.5" cy="7.5" r="1"/>',
        'chart' => '<path d="M18 20V10M12 20V4M6 20v-6"/>',
        'flag' => '<path d="M4 22V4a1 1 0 0 1 1-1h11l-1 4 1 4H5"/>',
        'arrow-left' => '<path d="M19 12H5M12 19l-7-7 7-7"/>',
        'arrow-up' => '<path d="M12 19V5M5 12l7-7 7 7"/>',
        'external' => '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><path d="M15 3h6v6M10 14L21 3"/>',
        'message' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'info' => '<circle cx="12" cy="12" r="9"/><path d="M12 16v-4M12 8h.01"/>',
        'alert' => '<path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
        'refresh' => '<path d="M23 4v6h-6M1 20v-6h6"/><path d="M3.5 9a9 9 0 0 1 14.9-3.4L23 10M1 14l4.6 4.4A9 9 0 0 0 20.5 15"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M7 10l5 5 5-5"/><path d="M12 15V3"/>',
        'star' => '<path d="M12 2l3 6.5 7 1-5 5 1.2 7L12 18l-6.2 3.5L7 14.5l-5-5 7-1z"/>',
        'rss' => '<path d="M4 11a9 9 0 0 1 9 9"/><path d="M4 4a16 16 0 0 1 16 16"/><circle cx="5" cy="19" r="1" fill="currentColor"/>',
        'terminal' => '<path d="M4 17l6-6-6-6M12 19h8"/>',
        'book' => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
        'grid' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/>',
        'strike' => '<path d="M4 12h16"/><path d="M17.5 7.5A4.5 4.5 0 0 0 13 4H11a4 4 0 0 0-1.6 7.7"/><path d="M6.5 16.5A4.5 4.5 0 0 0 11 20h2a4 4 0 0 0 1.6-7.7"/>',
        'heading' => '<path d="M6 4v16M18 4v16M6 12h12"/>',
        'list-ol' => '<path d="M10 6h11M10 12h11M10 18h11"/><path d="M4 6h1v4"/><path d="M4 10h2"/><path d="M6 18H4c0-1 2-2 2-3s-1-1.5-2-1"/>',
        'table' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M3 15h18M9 4v16M15 4v16"/>',
        'minus' => '<path d="M5 12h14"/>',
        'maximize' => '<path d="M8 3H5a2 2 0 0 0-2 2v3M21 8V5a2 2 0 0 0-2-2h-3M3 16v3a2 2 0 0 0 2 2h3M16 21h3a2 2 0 0 0 2-2v-3"/>',
        'smile' => '<circle cx="12" cy="12" r="9"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><path d="M9 9h.01M15 9h.01"/>',
    ] + icon_paths_more(); // core/icons.php: the rest of the built-in set
}

/**
 * Avatar image or letter fallback. $user needs id, username, avatar (and display_name for the letter and the tooltip).
 * $marks = false leaves out the online dot and the plugins' corner marks (a picture field's placeholder).
 */
function avatar(?array $user, int $size = 32, bool $link = true, bool $marks = true): string
{
    $name = $user !== null ? user_name($user) : '?';
    $cls = 'avatar avatar-' . $size;
    $style = '--s:' . $size . 'px';
    if (!empty($user['avatar'])) {
        $img = '<img class="' . $cls . '" style="' . $style . '" src="' . h(upload_url((string)$user['avatar'])) . '" width="' . $size . '" height="' . $size . '" alt="' . h($name) . '" loading="lazy">';
    } else {
        $hue = $name === '?' ? 0 : crc32(mb_strtolower((string)($user['username'] ?? $name))) % 360; // the colour stays when the display name changes
        $img = '<span class="' . $cls . ' avatar-letter" style="' . $style . ';--hue:' . $hue . '">' . h(mb_strtoupper(mb_substr($name, 0, 1))) . '</span>';
    }
    if (!$marks) return $img;
    if (user_is_guest($user)) $link = false; // a guest author has no profile page
    $online = $user !== null && user_online($user);
    if ($online) $img .= '<i class="online-dot" style="' . $style . '" title="' . h(t('Online')) . '"></i>';
    $mark = $user !== null ? (string)hook('user.avatar_after', '', ['user' => $user, 'size' => $size]) : ''; // a plugin's corner mark (a verified badge)
    $img .= $mark;
    if (!$link || $user === null) return $online || $mark !== '' ? '<span class="avatar-link' . ($online ? ' avatar-online' : '') . '">' . $img . '</span>' : $img;
    return '<a class="avatar-link' . ($online ? ' avatar-online' : '') . '" href="' . h(user_url($user)) . '" title="' . h($name) . '">' . $img . '</a>';
}

/** Whether a member counts as online: seen in the last 15 minutes (the window the Statistics card uses) and the setting online_dot is on. */
function user_online(array $user): bool
{
    if ((int)($user['last_seen'] ?? 0) <= 0 || setting('online_dot', '1') !== '1') return false;
    return now() - (int)$user['last_seen'] < 900;
}

/**
 * <time> for a unix timestamp. The server prints the site time zone (relative text, or an absolute date after a month) with the
 * absolute time as tooltip; app.js re-renders both in the visitor's own time zone. $fmt: rel | date (Sep 7, 2026) | month (Sep 2026) | full (2026-09-07 14:05).
 */
function time_tag(int $ts, string $fmt = 'rel', string $class = ''): string
{
    $text = match ($fmt) { 'date' => date('M j, Y', $ts), 'month' => date('M Y', $ts), 'full' => date('Y-m-d H:i', $ts), default => human_time($ts) };
    return '<time datetime="' . date('c', $ts) . '" data-fmt="' . h($fmt) . '" title="' . date('Y-m-d H:i', $ts) . '"' . ($class !== '' ? ' class="' . h($class) . '"' : '') . '>' . h($text) . '</time>';
}

/**
 * "You can post again in 3 minutes" with a clock that runs down and puts the form back when it reaches zero.
 * Under ten minutes it ticks by the second; a longer wait shows the words and the local time it ends (app.js does both).
 */
function post_hold_notice(array $hold): string
{
    if ($hold === []) return '';
    return '<div class="post-hold" data-hold-until="' . (int)$hold['until'] . '">' . icon('clock')
        . '<div><b data-hold-text>' . h((string)$hold['message']) . '</b>'
        . '<div class="muted small">' . t('You can post again at %s.', time_tag((int)$hold['until'], 'full')) . '</div></div></div>';
}

/**
 * The name shown for a member: their display name when display names are on and they set one, else the username.
 * Profile addresses, sign-in and @mentions always use the username. null (a deleted account) gives "deleted".
 */
function user_name(?array $user): string
{
    if ($user === null) return t('deleted');
    $display = (string)($user['display_name'] ?? '');
    return $display !== '' && display_names_on() ? $display : (string)($user['username'] ?? '?');
}

function user_link(?array $user, string $class = 'user-link'): string
{
    if ($user === null) return '<span class="' . h($class) . ' user-deleted">' . t('deleted') . '</span>';
    if (user_is_guest($user)) return '<span class="' . h($class) . ' user-guest" dir="auto">' . h(user_name($user)) . '</span>' . hook('user.link_after', '', ['user' => $user, 'class' => $class]); // post_author(): no profile to link to
    $g = str_contains($class, 'plain') ? null : group_by_id((int)($user['group_id'] ?? 0)); // "plain": no group colour (lists)
    $style = !empty($g['color']) ? ' style="color:' . h($g['color']) . '"' : '';
    $name = user_name($user);
    $title = $name !== (string)$user['username'] ? ' title="@' . h((string)$user['username']) . '"' : ''; // a display name tells who it is on hover
    return '<a class="' . h($class) . '" href="' . h(user_url($user)) . '"' . $style . $title . ' dir="auto">' . h($name) . '</a>' . hook('user.link_after', '', ['user' => $user, 'class' => $class]);
}

/** A built-in icon by name, or an uploaded image (a path under uploads/, e.g. site/cat_3.png) as an icon-sized <img>; '' when neither. */
function icon_any(string $name): string
{
    if ($name === '' || $name === 'none') return '';
    if (str_starts_with($name, 'emoji:')) return '<span class="icon icon-emoji" aria-hidden="true">' . h(substr($name, 6)) . '</span>';
    if (str_contains($name, '/')) return '<img class="icon icon-img" src="' . h(upload_url($name)) . '" alt="" loading="lazy">';
    return isset(icon_set()[$name]) ? icon($name) : '';
}

/** The category's icon when the admin picked one or uploaded an image in Admin → Categories, else ''. */
function category_icon(array $cat): string
{
    return icon_any((string)($cat['icon'] ?? ''));
}

function category_badge(?array $cat, bool $link = true): string
{
    if ($cat === null) return '';
    $inner = category_icon($cat) . h($cat['name']);
    return $link ? '<a class="cat-badge" href="' . h(category_url($cat)) . '">' . $inner . '</a>' : '<span class="cat-badge">' . $inner . '</span>';
}

function tag_badge(array $tag): string
{
    return '<a class="tag-badge" href="' . h(tag_url($tag)) . '">' . h($tag['name']) . '</a>';
}

/** Pagination links. $url_fn(int $page): string */
function pagination(array $p, callable $url_fn): string
{
    if ($p['pages'] <= 1) return '';
    $cur = $p['page']; $last = $p['pages'];
    $pages = array_unique(array_filter([1, 2, $cur - 2, $cur - 1, $cur, $cur + 1, $cur + 2, $last - 1, $last], static fn(int $n): bool => $n >= 1 && $n <= $last));
    sort($pages);
    $html = '<nav class="pagination" aria-label="Pagination">';
    if ($cur > 1) $html .= '<a class="page-prev" href="' . h($url_fn($cur - 1)) . '" rel="prev">' . icon('chevron-left') . '</a>';
    $prev = 0;
    foreach ($pages as $n) {
        if ($prev && $n - $prev > 1) $html .= '<span class="page-gap">…</span>';
        $html .= $n === $cur ? '<span class="page-cur">' . $n . '</span>' : '<a href="' . h($url_fn($n)) . '">' . $n . '</a>';
        $prev = $n;
    }
    if ($cur < $last) $html .= '<a class="page-next" href="' . h($url_fn($cur + 1)) . '" rel="next">' . icon('chevron-right') . '</a>';
    return $html . '</nav>';
}

/**
 * Under a topic list whose site loads more while scrolling (setting list_paging = scroll): the Load more button that
 * assets/app.js presses by itself near the end of the page. It follows the rel="next" link of $pagination, which stays
 * under it (updated as pages come in), so crawlers, visitors without JS and anyone who wants to jump still have pages.
 */
function list_more_html(string $pagination): string
{
    if (setting('list_paging', 'pages') !== 'scroll' || !str_contains($pagination, 'rel="next"')) return '';
    return '<div class="list-more" data-list-more data-loading="' . h(t('Loading…')) . '" data-retry="' . h(t('Could not load more. Try again')) . '" data-end="' . h(t('You have seen every topic in this list.')) . '">'
        . '<button type="button" class="btn">' . t('Load more') . '</button></div>';
}

/**
 * One member.actions button: a link, or with 'post' a form that POSTs to its url with the CSRF token and back (the page it is
 * on). Keys: label, url, icon, count, title, post; $class carries the place's look (and is-done when the item says done).
 */
function member_action_html(string $id, array $a, string $class): string
{
    $inner = (!empty($a['icon']) ? icon((string)$a['icon']) : '') . '<span>' . h((string)($a['label'] ?? '')) . '</span>' . (!empty($a['count']) ? '<b class="me-count">' . h((string)$a['count']) . '</b>' : '');
    $attrs = ' class="' . h($class . (!empty($a['done']) ? ' is-done' : '')) . '" data-action="' . h($id) . '"' . (!empty($a['title']) ? ' title="' . h((string)$a['title']) . '"' : '');
    if (empty($a['post'])) return '<a' . $attrs . ' href="' . h((string)($a['url'] ?? '')) . '">' . $inner . '</a>';
    return '<form method="post" action="' . h((string)($a['url'] ?? '')) . '" class="member-action-form">' . csrf_field() . '<input type="hidden" name="back" value="' . h(current_path()) . '"><button type="submit"' . $attrs . '>' . $inner . '</button></form>';
}

function tabs(array $items, string $class = 'tabs'): string
{
    $html = '<nav class="' . h($class) . '">';
    foreach ($items as $key => $it) {
        if (!empty($it['html'])) { $html .= $it['html']; continue; }
        $html .= '<a class="tab' . (!empty($it['active']) ? ' active' : '') . '" href="' . h((string)$it['url']) . '" data-tab="' . h((string)$key) . '">' . (!empty($it['icon']) ? icon_any((string)$it['icon']) : '') . '<span>' . h((string)$it['label']) . '</span>' . (!empty($it['badge']) ? '<b class="badge">' . h((string)$it['badge']) . '</b>' : '') . '</a>';
    }
    return $html . '</nav>';
}

/* ---------------------------------------------------------------- forms */

function form_row(string $label, string $field, string $help = ''): string
{
    return '<div class="form-row"><label>' . h($label) . '</label>' . $field . ($help !== '' ? '<div class="form-help">' . $help . '</div>' : '') . '</div>';
}

function input(string $name, string $value = '', array $attr = []): string
{
    $attr += ['type' => 'text'];
    $a = '';
    foreach ($attr as $k => $v) {
        if ($v === false || $v === null) continue; // an attribute that is off is left out: required => false must not print required=""
        $a .= $v === true ? ' ' . $k : ' ' . $k . '="' . h((string)$v) . '"';
    }
    return '<input name="' . h($name) . '" value="' . h($value) . '"' . $a . '>';
}

function textarea(string $name, string $value = '', array $attr = []): string
{
    $attr += ['rows' => 5];
    $a = '';
    foreach ($attr as $k => $v) if ($v !== false && $v !== null) $a .= $v === true ? ' ' . $k : ' ' . $k . '="' . h((string)$v) . '"';
    return '<textarea name="' . h($name) . '"' . $a . '>' . h($value) . '</textarea>';
}

function select(string $name, array $options, string $value = '', array $attr = []): string
{
    $a = '';
    foreach ($attr as $k => $v) if ($v !== false && $v !== null) $a .= $v === true ? ' ' . $k : ' ' . $k . '="' . h((string)$v) . '"';
    $html = '<select name="' . h($name) . '"' . $a . '>';
    foreach ($options as $k => $label) $html .= '<option value="' . h((string)$k) . '"' . ((string)$k === $value ? ' selected' : '') . '>' . h((string)$label) . '</option>';
    return $html . '</select>';
}

function checkbox(string $name, bool $checked, string $label): string
{
    return '<label class="check"><input type="checkbox" name="' . h($name) . '" value="1"' . ($checked ? ' checked' : '') . '> ' . h($label) . '</label>';
}

/** A tiny POST form with one button (for actions like like/delete/pin). */
function action_form(string $url, string $button_html, array $hidden = [], string $class = '', string $confirm = ''): string
{
    $h = '';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . h($k) . '" value="' . h((string)$v) . '">';
    return '<form method="post" action="' . h($url) . '" class="action-form ' . h($class) . '" data-ajax="1"' . ($confirm !== '' ? ' data-confirm="' . h($confirm) . '"' : '') . '>' . csrf_field() . $h . $button_html . '</form>';
}

/** Markdown editor widget shared by new topic, reply and edit forms. */
/** $opts: scope (draft key such as "topic-new", "reply-12", "post-34"), ctx (passed to editor.options hook). */
function editor(string $name, string $value = '', string $placeholder = '', array $opts = []): string
{
    return view('editor', ['name' => $name, 'value' => $value, 'placeholder' => $placeholder, 'scope' => (string)($opts['scope'] ?? ''), 'ctx' => (array)($opts['ctx'] ?? [])]);
}

/**
 * The right side of the header as the list region header.right: search, new topic, language, theme, notifications and
 * the account menu (sign in / sign up for guests). Plugins add items (['html' => …, 'label' => …, 'weight' => …]) and
 * Admin → Widgets hides or reorders everything. Weights: search -20, new topic -10, plugin items 0 unless they say
 * otherwise (so a new icon lands right after the new-topic button), language 10, theme 20, notifications 30, account 40.
 * The two older HTML regions header.right.before_search / after_search still work and sit around the search box.
 */
/**
 * The account list (region header.user_menu), once per request: the header's account menu shows all of it, the member card the
 * "you" items as a grid of shortcuts. Items: label, url, icon, count, group ("you" by default, or "site"), weight, and card => false
 * to keep an item out of the card's grid (Profile: the card's own avatar and name already open it).
 */
function user_menu_items(array $me): array
{
    return request_cache('user_menu_items', static fn(): array => region_list('header.user_menu', [
        'profile' => ['label' => t('Profile'), 'url' => user_url($me), 'icon' => 'user', 'weight' => 1, 'card' => false],
        'bookmarks' => ['label' => t('Bookmarks'), 'url' => user_url($me) . '/bookmarks', 'icon' => 'bookmark', 'weight' => 10],
        'settings' => ['label' => t('Settings'), 'url' => url('/settings'), 'icon' => 'settings', 'group' => 'site', 'weight' => 90],
    ] + (is_mod() ? ['review' => ['label' => t('Review queue'), 'url' => url('/review'), 'icon' => 'check', 'count' => review_count() ?: '', 'group' => 'site', 'weight' => 95]] : []) // moderators: what waits for them
      + (is_admin() ? ['admin' => ['label' => t('Admin'), 'url' => admin_url(), 'icon' => 'shield', 'group' => 'site', 'weight' => 100]] : []), ['user' => $me])) ?? [];
}

/**
 * Theme and language as two small round buttons plus the row of languages the second one opens: on phones they leave the
 * header for the account menu (members) or the top of the drawer (visitors). Same controls as the header's: data-toggle="theme"
 * and the POST /language form. Returns [buttons, languages row] ('' for the row when the site has one language).
 */
function quick_prefs_html(): array
{
    // the same switches as the header: what an admin hid in Admin → Widgets → header.right stays hidden on phones too
    $hidden = layout_hidden_items('header.right');
    $buttons = isset($hidden['theme']) ? '' : '<button class="qp-btn theme-toggle" type="button" data-toggle="theme" aria-label="' . t('Toggle theme') . '" title="' . t('Toggle theme') . '">' . icon('sun', 'theme-sun') . icon('moon', 'theme-moon') . '</button>';
    $row = '';
    $langs = lang_available();
    if (count($langs) > 1 && !isset($hidden['lang'])) {
        $buttons .= '<button class="qp-btn" type="button" data-qp-langs aria-expanded="false" aria-label="' . t('Language') . '" title="' . t('Language') . '">' . icon('languages') . '</button>';
        $pills = '';
        foreach ($langs as $code => $name) $pills .= '<button type="submit" name="code" value="' . h((string)$code) . '"' . ($code === lang_code() ? ' class="active"' : '') . '>' . h((string)$name) . '</button>';
        $row = '<form class="qp-langs" method="post" action="' . h(url('/language')) . '" hidden>' . csrf_field() . '<input type="hidden" name="back" value="' . h(current_path()) . '">' . $pills . '</form>';
    }
    return ['<span class="quick-prefs">' . $buttons . '</span>', $row];
}

function header_right_items(?array $me, int $unread, array $user_menu): array
{
    $items = [];
    $before = region('header.right.before_search', [], '', false);
    if (trim($before) !== '') $items['before_search'] = ['html' => '<div class="region region-header-right-before_search">' . $before . '</div>', 'label' => t('Plugins (left of search)'), 'weight' => -15];
    $items['search'] = ['label' => t('Search'), 'weight' => -20, 'html' => '<form class="search-form" action="' . h(url('/search')) . '" method="get" role="search">' . icon('search') . '<input type="search" name="q" placeholder="' . t('Search') . '" value="' . h(get_str('q', 200)) . '" aria-label="' . t('Search') . '"></form>'
        . '<a class="icon-btn search-toggle" href="' . h(url('/search')) . '" aria-label="' . t('Search') . '">' . icon('search') . '</a>'];
    $after = region('header.right.after_search', [], '', false);
    if (trim($after) !== '') $items['after_search'] = ['html' => '<div class="region region-header-right-after_search">' . $after . '</div>', 'label' => t('Plugins (right of search)'), 'weight' => -5];
    if ($me !== null && can('post')) $items['new'] = ['label' => t('New Topic'), 'weight' => -10, 'html' => '<a class="icon-btn header-new-topic" href="' . h(new_topic_url()) . '" aria-label="' . t('New Topic') . '" title="' . t('New Topic') . '">' . icon('plus') . '</a>'];
    $langs = lang_available();
    if (count($langs) > 1) {
        $menu = '';
        foreach ($langs as $code => $name) $menu .= '<button type="submit" name="code" value="' . h((string)$code) . '"' . ($code === lang_code() ? ' class="active"' : '') . '>' . h((string)$name) . '</button>';
        $items['lang'] = ['label' => t('Language'), 'weight' => 10, 'html' => '<div class="dropdown lang-menu" data-dropdown><button class="icon-btn dropdown-toggle" type="button" aria-label="' . t('Language') . '" title="' . t('Language') . '" aria-haspopup="true">' . icon('globe') . '</button>'
            . '<div class="dropdown-menu"><form method="post" action="' . h(url('/language')) . '">' . csrf_field() . '<input type="hidden" name="back" value="' . h(current_path()) . '">' . $menu . '</form></div></div>'];
    }
    $items['theme'] = ['label' => t('Toggle theme'), 'weight' => 20, 'html' => '<button class="icon-btn theme-toggle" type="button" aria-label="' . t('Toggle theme') . '" data-toggle="theme">' . icon('sun', 'theme-sun') . icon('moon', 'theme-moon') . '</button>'];
    if ($me !== null) {
        $items['notifications'] = ['label' => t('Notifications'), 'weight' => 30, 'html' => '<a class="icon-btn notif-btn" href="' . h(url('/notifications')) . '" aria-label="' . t('Notifications') . '">' . icon('bell') . '<b class="badge' . ($unread > 0 ? '' : ' hidden') . '" data-unread>' . $unread . '</b></a>'];
        $items['user'] = ['label' => t('Account menu'), 'weight' => 40, 'html' => view('user_menu', ['me' => $me, 'items' => $user_menu])];
    } else {
        $items['user'] = ['label' => t('Sign in / Sign up'), 'weight' => 40, 'html' => '<a class="btn btn-ghost" href="' . h(url('/login', current_path() !== '/' && !str_starts_with(current_path(), '/login') ? ['back' => current_path()] : [])) . '">' . t('Sign in') . '</a>'
            . (setting('allow_register', '1') === '1' ? '<a class="btn btn-primary" href="' . h(url('/register')) . '">' . t('Sign up') . '</a>' : '')];
    }
    return region_list('header.right', $items, ['user' => $me]);
}
