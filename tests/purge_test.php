<?php
/** Permanent deletion, the edit window, display names that are web addresses, and the New Topic button flag. Run with: php flatbb test */

function purge_test_sign_in(?int $uid): void
{
    request_cache('users_full', null, true);
    request_cache('me', null, true);
    request_cache('my_group', null, true);
    if ($uid === null) return;
    $u = user_by_id($uid);
    request_cache('me', static fn(): ?array => $u);
}

function test_content_purge_removes_a_reply_and_its_files(): void
{
    $cat = (int)val('SELECT id FROM fb_categories ORDER BY id LIMIT 1');
    $author = user_create('pg_author', 'pg_author@example.invalid', 'password-123');
    $fan = user_create('pg_fan', 'pg_fan@example.invalid', 'password-123');
    $tid = topic_create($cat, $author, 'A topic with a reply to purge', 'The opening post stays.');
    $keep = post_create((array)topic_by_id($tid), $author, 'This reply stays.');
    $gone = post_create((array)topic_by_id($tid), $author, 'This reply goes for good.');
    db_insert('fb_likes', ['user_id' => $fan, 'post_id' => $gone, 'topic_id' => $tid, 'created_at' => now()]);
    db_insert('fb_notifications', ['user_id' => $fan, 'kind' => 'reply', 'from_user_id' => $author, 'topic_id' => $tid, 'post_id' => $gone, 'content' => '', 'is_read' => 0, 'created_at' => now()]);
    @mkdir(UPLOAD_DIR . '/pg', 0755, true);
    file_put_contents(UPLOAD_DIR . '/pg/only.txt', 'x');
    file_put_contents(UPLOAD_DIR . '/pg/shared.txt', 'x');
    foreach ([[$gone, 'pg/only.txt'], [$gone, 'pg/shared.txt'], [$keep, 'pg/shared.txt']] as [$pid, $path]) {
        db_insert('fb_attachments', ['user_id' => $author, 'post_id' => $pid, 'name' => basename($path), 'path' => $path, 'mime' => 'text/plain', 'size' => 1, 'is_image' => 0, 'width' => 0, 'height' => 0, 'hash' => '', 'created_at' => now()]);
    }
    db_update('fb_posts', ['is_deleted' => 1], 'id=?', [$gone]);
    $r = content_purge([], [$gone]);
    test_same(null, post_by_id($gone), 'the reply row is gone');
    test_same(1, $r['replies'], 'one reply counted');
    test_same(0, (int)val('SELECT COUNT(*) FROM fb_likes WHERE post_id=?', [$gone]), 'its likes are gone');
    test_same(0, (int)val('SELECT COUNT(*) FROM fb_notifications WHERE post_id=?', [$gone]), 'its notifications are gone');
    test_same(false, is_file(UPLOAD_DIR . '/pg/only.txt'), 'a file only it used is deleted');
    test_same(true, is_file(UPLOAD_DIR . '/pg/shared.txt'), 'a file another post uses stays');
    test_same(1, (int)val('SELECT reply_count FROM fb_topics WHERE id=?', [$tid]), 'the topic counts the reply that stays');
    test_same(1, (int)val('SELECT post_count FROM fb_users WHERE id=?', [$author]), 'the author count follows');
    @unlink(UPLOAD_DIR . '/pg/shared.txt');
    @rmdir(UPLOAD_DIR . '/pg');

    $r = content_purge([$tid], []);
    test_same(null, topic_by_id($tid), 'a purged topic is gone');
    test_same(0, (int)val('SELECT COUNT(*) FROM fb_posts WHERE topic_id=?', [$tid]), 'with every post in it');
    test_same(1, $r['topics'], 'one topic counted');
}

function test_edit_window_limits_members_not_moderators(): void
{
    $cat = (int)val('SELECT id FROM fb_categories ORDER BY id LIMIT 1');
    $writer = user_create('pg_writer', 'pg_writer@example.invalid', 'password-123');
    $tid = topic_create($cat, $writer, 'A topic for the edit window', 'Opening post.');
    $pid = post_create((array)topic_by_id($tid), $writer, 'A reply written an hour ago.');
    db_update('fb_posts', ['created_at' => now() - 3600], 'id=?', [$pid]);
    $post = (array)post_by_id($pid);
    purge_test_sign_in($writer);
    save_settings(['edit_minutes' => '0']);
    test_same(true, can_edit_post($post), '0: the author may edit any time');
    save_settings(['edit_minutes' => '30']);
    test_same(false, can_edit_post($post), 'past the window: no more edits');
    db_update('fb_posts', ['created_at' => now() - 60], 'id=?', [$pid]);
    test_same(true, can_edit_post((array)post_by_id($pid)), 'inside the window: still editable');
    $admin = (int)val('SELECT u.id FROM fb_users u JOIN fb_groups g ON g.id=u.group_id WHERE g.is_admin=1 ORDER BY u.id LIMIT 1');
    db_update('fb_posts', ['created_at' => now() - 3600], 'id=?', [$pid]);
    purge_test_sign_in($admin);
    test_same(true, can_edit_post((array)post_by_id($pid)), 'moderators are not limited');
    save_settings(['edit_minutes' => '0']);
    purge_test_sign_in(null);
}

function test_display_name_cannot_be_a_web_address(): void
{
    $u = (array)user_by_id(user_create('pg_named', 'pg_named@example.invalid', 'password-123'));
    test_same('', display_name_check($u, 'Milad Cheraghi'), 'a plain name is fine');
    test_same('', display_name_check($u, 'Ali.Reza'), 'a dot inside a name is fine');
    test_same(true, display_name_check($u, 'https://example.ir') !== '', 'an address is refused');
    test_same(true, display_name_check($u, 'shop.example.com') !== '', 'a bare domain is refused');
}

function test_layout_card_has_new_reads_the_member_card_only(): void
{
    test_same(true, layout_card_has_new('<section class="card card-me card-me-card"><a data-action="new">x</a></section>'), 'the member card with New Topic');
    test_same(false, layout_card_has_new('<section class="card card-me card-me-card"></section><section class="card"><a data-action="new"></a></section>'), 'a button in another card does not count');
    test_same(false, layout_card_has_new('<section class="card"></section>'), 'no member card');
}

function test_md_video_and_audio_players(): void
{
    $html = md("![Trailer](https://example.com/media/trailer.mp4?v=2)");
    test_same(true, str_contains($html, '<video class="md-video" src="https://example.com/media/trailer.mp4?v=2" controls'), 'an .mp4 image becomes a video player');
    test_same(true, str_contains(md('![Song](/uploads/a.mp3)'), '<audio class="md-audio" src="/uploads/a.mp3" controls'), 'an .mp3 becomes an audio player');
    test_same(true, str_contains(md('![Pic](https://example.com/a.png)'), '<img src="https://example.com/a.png"'), 'pictures stay pictures');
    test_same(false, str_contains(md('![x](javascript:alert(1).mp4)'), '<video'), 'unsafe addresses stay text');
}

function test_tags_keep_words_with_spaces(): void
{
    test_same(['feature request', 'php'], tags_parse('Feature  Request, php'), 'a comma separates tags; a space stays inside one');
    test_same(['داستان کوتاه', 'رمان'], tags_parse('داستان کوتاه، رمان'), 'Persian words keep their space');
    test_same('feature-request', tag_normalize('feature request'), 'the address uses a hyphen');
    test_same(['feature request'], tags_parse('feature request, Feature-Request'), 'the same tag twice counts once');
}
