<?php
/** A small private forum: the group new members join, who may post, and notification retention. Run with: php flatbb test */

function test_register_group_is_used_for_new_members(): void
{
    db_insert_ignore('fb_groups', ['name' => 'Readers', 'slug' => 'pf_readers', 'color' => '', 'is_admin' => 0, 'is_mod' => 0, 'permissions' => json_encode_value(['bookmark']), 'sort' => 9]);
    request_cache('groups', null, true);
    $readers = (int)val("SELECT id FROM fb_groups WHERE slug='pf_readers'");
    $member = (int)val("SELECT id FROM fb_groups WHERE slug='member'");
    $mod = (int)val("SELECT id FROM fb_groups WHERE slug='moderator'");
    save_settings(['register_group' => (string)$readers]);
    $id = user_create('pf_reader', 'pf_reader@example.invalid', 'password-123');
    test_same($readers, (int)val('SELECT group_id FROM fb_users WHERE id=?', [$id]), 'a new sign-up joins the chosen group');
    save_settings(['register_group' => (string)$mod]);
    test_same($member, register_group_id(), 'a moderator group is never handed out at sign-up');
    test_same(false, isset(register_group_options()[(string)$mod]), 'and is not offered in the setting');
    save_settings(['register_group' => '0']);
    test_same($member, register_group_id(), 'the default stays Members');
    $u = (array)user_by_id($id);
    test_same(false, user_can($u, 'post'), 'a reader may not post topics');
    test_same(true, user_can($u, 'bookmark'), 'but keeps what the group allows');
}

function test_notify_keep_days_controls_cleanup(): void
{
    $uid = user_create('pf_notified', 'pf_notified@example.invalid', 'password-123');
    $old = now() - 86400 * 40;
    db_insert('fb_notifications', ['user_id' => $uid, 'kind' => 'system', 'from_user_id' => 0, 'topic_id' => 0, 'post_id' => 0, 'content' => 'old', 'is_read' => 1, 'created_at' => $old]);
    save_settings(['notify_keep_days' => '0']);
    cron_cleanup();
    test_same(1, (int)val('SELECT COUNT(*) FROM fb_notifications WHERE user_id=?', [$uid]), '0 keeps read notifications');
    save_settings(['notify_keep_days' => '30']);
    cron_cleanup();
    test_same(0, (int)val('SELECT COUNT(*) FROM fb_notifications WHERE user_id=?', [$uid]), 'older than 30 days: deleted');
    save_settings(['notify_keep_days' => '90']);
}
