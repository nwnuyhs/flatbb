<?php
/** Deprecation notices, editor buttons, likes on behalf of a member, one-line Markdown, secret plugin settings, edited language packs. Run with: php flatbb test */

function test_a_deprecated_function_never_stops_a_request(): void
{
    $level = error_reporting(E_ALL);
    try {
        trigger_error('curl_close() is deprecated', E_USER_DEPRECATED);
        $threw = false;
        try { trigger_error('a real warning', E_USER_WARNING); } catch (ErrorException) { $threw = true; }
        test_same(true, $threw, 'warnings are still errors');
    } finally {
        error_reporting($level);
    }
}

function test_core_calls_nothing_php_85_deprecated(): void
{
    $found = [];
    foreach (array_merge(glob(ROOT . '/core/*.php') ?: [], glob(ROOT . '/app/*.php') ?: [], glob(ROOT . '/app/views/*.php') ?: []) as $file) {
        foreach (token_get_all((string)file_get_contents($file)) as $t) {
            if (is_array($t) && $t[0] === T_STRING && in_array(strtolower($t[1]), ['curl_close', 'curl_share_close', 'imagedestroy', 'finfo_close', 'xml_parser_free', 'mysqli_execute'], true)) $found[] = basename($file) . ':' . $t[2] . ' ' . $t[1];
        }
    }
    test_same([], $found, 'no function that PHP 8.5 deprecated');
}

function test_editor_buttons_can_be_hidden_from_one_group(): void
{
    $member = user_create('eb_member', 'eb_member@example.invalid', 'password-123');
    $gid = (int)user_by_id($member)['group_id'];
    save_settings(['layout_item_groups' => json_encode_value(['composer.toolbar' => ['table' => [$gid], 'hr' => [$gid + 1000]]])]);
    foreach (['layout_item_groups', 'users_full', 'me', 'my_group'] as $k) request_cache($k, null, true);
    $u = user_by_id($member);
    request_cache('me', static fn(): ?array => $u);
    $seen = region_list('composer.toolbar', editor_buttons());
    test_same(false, isset($seen['table']), 'hidden from this group');
    test_same(true, isset($seen['hr']), 'a rule for another group does not count');
    test_same(true, isset($seen['bold']), 'the rest stays');
    save_settings(['layout_item_groups' => '{}']);
    foreach (['layout_item_groups', 'me', 'my_group'] as $k) request_cache($k, null, true);
    test_same(true, isset(layout_core_items('composer.toolbar')['bold']['label']), 'Admin → Widgets lists the core buttons');
}

function test_editor_separators_never_stand_alone(): void
{
    $sep = ['html' => '|'];
    $b = ['title' => 'x'];
    test_same(['a', 'sep2', 'b'], array_keys(editor_trim_separators(['sep1' => $sep, 'a' => $b, 'sep2' => $sep, 'b' => $b, 'sep3' => $sep])), 'none first or last');
    test_same(2, count(array_filter(array_keys(editor_trim_separators(['a' => $b, 'sep1' => $sep, 'sep2' => $sep, 'b' => $b])), static fn($k): bool => !str_starts_with((string)$k, 'sep'))), 'both buttons stay');
    test_same(3, count(editor_trim_separators(['a' => $b, 'sep1' => $sep, 'sep2' => $sep, 'b' => $b])), 'two in a row become one');
}

function test_post_like_set_does_what_the_button_does(): void
{
    $cat = (int)val('SELECT id FROM fb_categories ORDER BY id LIMIT 1');
    $author = user_create('lk_author', 'lk_author@example.invalid', 'password-123');
    $fan = user_create('lk_fan', 'lk_fan@example.invalid', 'password-123');
    $tid = topic_create($cat, $author, 'A topic somebody likes', 'The opening post.');
    $post = (array)one('SELECT * FROM fb_posts WHERE topic_id=? ORDER BY id LIMIT 1', [$tid]);
    test_same(true, post_like_set($post, $fan, true), 'liked');
    test_same(false, post_like_set($post, $fan, true), 'a second like changes nothing');
    test_same(1, (int)val('SELECT like_count FROM fb_posts WHERE id=?', [(int)$post['id']]), 'the post counts one');
    test_same(1, (int)val('SELECT like_count FROM fb_users WHERE id=?', [$author]), 'so does the author');
    test_same(1, (int)val("SELECT COUNT(*) FROM fb_notifications WHERE user_id=? AND kind='like'", [$author]), 'the author is told once');
    test_same(true, post_like_set($post, $fan, false), 'taken back');
    test_same(false, post_like_set($post, $fan, false), 'nothing left to take back');
    test_same(0, (int)val('SELECT like_count FROM fb_topics WHERE id=?', [$tid]), 'the topic count is back');
    test_same(false, post_like_set(['is_deleted' => 1] + $post, $fan, true), 'a deleted post cannot be liked');
}

function test_md_line_is_inline_only(): void
{
    test_same('Talk about <strong>bold</strong> and <code>a*b</code>', md_line("Talk about **bold**\nand `a*b`"), 'bold and code, no paragraph');
    test_same('&lt;script&gt;', md_line('<script>'), 'HTML is escaped');
    test_same('# not a heading', md_line('# not a heading'), 'no headings');
    test_contains('<a href="https://example.com"', md_line('[docs](https://example.com)'), 'links');
    test_not_contains('<img', md_line('![x](https://example.com/a.png)'), 'no pictures');
    test_not_contains('javascript:', str_replace('[x](javascript:alert(1))', '', md_line('[x](javascript:alert(1))')), 'unsafe addresses are not linked');
}

function test_secret_plugin_setting_is_kept_and_never_printed(): void
{
    $id = 'zz_secret_test';
    $dir = PLUGIN_DIR . '/' . $id;
    @mkdir($dir, 0755, true);
    file_put_contents($dir . '/plugin.php', "<?php\nif (!defined('FLATBB')) exit;\nreturn ['id' => '$id', 'name' => 'Secret', 'version' => '1.0.0', 'description' => 'x', 'settings' => ['token' => ['type' => 'secret', 'label' => 'Token', 'default' => ''], 'note' => ['type' => 'text', 'label' => 'Note', 'default' => '']]];\n");
    try {
        plugin_sync();
        plugin_enable($id);
        plugin_save_settings($id, plugin_settings_from_post($id, ['token' => 'tok-1234567890-abcd', 'note' => 'n']));
        test_same('tok-1234567890-abcd', plugin_setting($id, 'token'), 'saved');
        test_not_contains('tok-1234567890', plugin_settings_form($id), 'the form does not print it');
        plugin_save_settings($id, plugin_settings_from_post($id, ['token' => '', 'note' => 'm']));
        test_same('tok-1234567890-abcd', plugin_setting($id, 'token'), 'an empty field keeps it');
        test_same('m', plugin_setting($id, 'note'), 'the rest is saved');
        plugin_save_settings($id, plugin_settings_from_post($id, ['token' => '', 'token_clear' => '1']));
        test_same('', plugin_setting($id, 'token'), 'the box clears it');
    } finally {
        try { plugin_disable($id); } catch (Throwable) {}
        @unlink($dir . '/plugin.php');
        @rmdir($dir);
        db_delete('fb_plugins', 'id=?', [$id]);
        plugins(true);
    }
}

function test_upgrade_keeps_texts_a_site_changed_in_a_shipped_pack(): void
{
    $base = sys_get_temp_dir() . '/flatbb-lang-edits-' . getmypid();
    foreach (['old', 'new'] as $d) @mkdir($base . '/' . $d, 0777, true);
    try {
        $shipped = lang_pack_php('de', ['__name' => 'Deutsch', 'Reply' => 'Antworten', 'Save' => 'Speichern']);
        file_put_contents($base . '/de-as-shipped', $shipped);
        file_put_contents($base . '/old/de.php', lang_pack_php('de', ['__name' => 'Deutsch', 'Reply' => 'Antwort schreiben', 'Save' => 'Speichern']));
        file_put_contents($base . '/old/fr.php', str_replace("\n", "\r\n", lang_pack_php('fr', ['__name' => 'Français', 'Reply' => 'Repondre'])));
        file_put_contents($base . '/sums.json', json_encode(['de.php' => upgrade_pack_sum($base . '/de-as-shipped'), 'fr.php' => sha1(lang_pack_php('fr', ['__name' => 'Français', 'Reply' => 'Repondre']))]));
        file_put_contents($base . '/new/de.php', lang_pack_php('de', ['__name' => 'Deutsch', 'Reply' => 'Antworten', 'Save' => 'Speichern', 'New string' => 'Neu']));
        file_put_contents($base . '/new/fr.php', lang_pack_php('fr', ['__name' => 'Français', 'Reply' => 'Répondre']));
        test_same(['de.php' => 1], upgrade_keep_language_edits($base . '/old', $base . '/new', $base . '/sums.json'), 'only the edited pack, one text');
        $de = include $base . '/new/de.php';
        test_same('Antwort schreiben', $de['Reply'], 'the text of the site stays');
        test_same('Neu', $de['New string'], 'the new string arrives');
        test_same('Répondre', (include $base . '/new/fr.php')['Reply'], 'an untouched pack is the release, CRLF or not');
        test_same([], upgrade_keep_language_edits($base . '/old', $base . '/new', $base . '/missing.json'), 'no checksums: nothing to do');
    } finally {
        upgrade_rmdir($base);
    }
}
