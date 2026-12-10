<?php
/**
 * One post in the stream. Variables: post, topic, head (the opening post on its page: title, bar and header region html from topic.php).
 * In-loop slots (no DB in hooks): post.before, post.name, post.meta, post.content_after, post.actions (list), post.after
 */
$u = $post['user'];
$deleted = (int)$post['is_deleted'] === 1;
$pending = (int)$post['is_deleted'] === REVIEW_PENDING; // waiting for review: its author and the moderators see it, marked
$ctx = ['post' => $post, 'topic' => $topic];
$actions = [];
if (uid() > 0 && !$deleted && !$pending) {
    $actions['like'] = ['html' => action_form(url('/post/' . $post['id'] . '/like'), '<button type="submit" class="act' . ($post['liked'] ? ' active' : '') . '" data-like title="' . ($post['liked'] ? t('Unlike') : t('Like')) . '">' . icon('heart') . '<span data-count>' . ((int)$post['like_count'] ?: '') . '</span></button>', [], 'inline')];
    if (can('reply') && ((int)$topic['is_locked'] === 0 || is_mod())) {
        $actions['reply'] = ['html' => '<button type="button" class="act" data-reply-to-post="' . (int)$post['id'] . '" data-username="' . h($u['username'] ?? '') . '">' . icon('reply') . '<span>' . t('Reply') . '</span></button>'];
        $actions['quote'] = ['html' => '<button type="button" class="act" data-quote-post="' . (int)$post['id'] . '">' . icon('quote') . '<span>' . t('Quote') . '</span></button>'];
    }
    if (can_edit_post($post)) {
        $actions['edit'] = ['html' => '<a class="act" href="' . h((int)$post['floor'] === 0 ? url('/t/' . $topic['id'] . '/edit') : url('/post/' . $post['id'] . '/edit')) . '">' . icon('edit') . '<span>' . t('Edit') . '</span></a>'];
        if ((int)$post['floor'] > 0) $actions['delete'] = ['html' => action_form(url('/post/' . $post['id'] . '/delete'), '<button type="submit" class="act danger">' . icon('trash') . '<span>' . t('Delete') . '</span></button>', [], 'inline', t('Delete this reply?'))];
    }
} elseif ((int)$post['like_count'] > 0) {
    $actions['like'] = ['html' => '<span class="act">' . icon('heart') . '<span>' . (int)$post['like_count'] . '</span></span>'];
}
if ($pending && can_edit_post($post)) { // while it waits its author may still fix or withdraw it
    $actions['edit'] = ['html' => '<a class="act" href="' . h((int)$post['floor'] === 0 ? url('/t/' . $topic['id'] . '/edit') : url('/post/' . $post['id'] . '/edit')) . '">' . icon('edit') . '<span>' . t('Edit') . '</span></a>'];
    if ((int)$post['floor'] > 0) $actions['delete'] = ['html' => action_form(url('/post/' . $post['id'] . '/delete'), '<button type="submit" class="act danger">' . icon('trash') . '<span>' . t('Delete') . '</span></button>', [], 'inline', t('Delete this reply?'))];
}
if ($deleted && is_mod()) $actions['restore'] = ['html' => action_form(url('/post/' . $post['id'] . '/delete'), '<button type="submit" class="act">' . icon('refresh') . '<span>' . t('Restore') . '</span></button>', ['action' => 'restore'], 'inline')];
if ($deleted && is_admin() && (int)$post['floor'] > 0) $actions['purge'] = ['html' => action_form(url('/post/' . $post['id'] . '/delete'), '<button type="submit" class="act danger">' . icon('trash') . '<span>' . t('Delete permanently') . '</span></button>', ['action' => 'purge'], 'inline', t('Delete this reply for good, with its uploaded files? This cannot be undone.'))];
$author_group = $u !== null ? group_by_id((int)($u['group_id'] ?? 0)) : null; // cached: no query in the loop
if (is_mod() && $u !== null && (int)$u['id'] !== uid() && !(int)($author_group['is_admin'] ?? 0) && !(int)($author_group['is_mod'] ?? 0)) {
    $actions['moderate'] = ['html' => '<a class="act" href="' . h(url('/u/' . rawurlencode((string)$u['username']) . '/moderate')) . '" title="' . t('Ban or delete this member') . '">' . icon('lock') . '<span>' . t('Ban') . '</span></a>', 'weight' => 90];
}
$actions['link'] = ['html' => '<a class="act" href="' . h(url('/post/' . $post['id'])) . '" data-copy="' . h(absolute_url('/post/' . $post['id'])) . '" title="' . t('Copy link to this post') . '">' . icon('link') . '<span>' . t('Link') . '</span></a>'];
$actions = region_list('post.actions', $actions, $ctx);
$head = $head ?? null;
?>
<?= slot('post.before', $ctx) ?>
<article class="post<?= $deleted ? ' deleted' : '' ?><?= $pending ? ' post-pending' : '' ?><?= (int)$post['floor'] === 0 ? ' first' : '' ?>" id="post-<?= (int)$post['id'] ?>" data-post-id="<?= (int)$post['id'] ?>" data-floor="<?= (int)$post['floor'] ?>" data-slot="post">
  <?php if ($head): ?><header class="topic-head" data-slot="topic.header"><?= raw((string)$head['title']) ?><?= raw((string)$head['bar']) ?></header><?= raw((string)$head['region']) ?><?php endif; ?>
  <header class="post-head">
    <div class="post-avatar"><?= avatar($u, 40) ?></div>
    <div class="post-who">
      <div class="post-name">
        <?= user_link($u) ?>
        <?php if ((int)$post['floor'] > 0 && (int)$post['user_id'] > 0 && (int)$post['user_id'] === (int)($topic['user_id'] ?? 0)): ?><span class="flag flag-op" title="<?= t('Topic author') ?>"><?= t('OP') ?></span><?php endif; ?>
        <?php $g = $u ? group_by_id((int)$u['group_id']) : null; if ($g && ((int)$g['is_admin'] || (int)$g['is_mod'])): ?><span class="flag" style="<?= !empty($g['color']) ? 'color:' . h($g['color']) : '' ?>"><?= h($g['name']) ?></span><?php endif; ?>
        <?php if ($pending): ?><span class="flag flag-pending"><?= icon('clock') ?><?= t('Awaiting approval') ?></span><?php endif; ?>
        <?= slot('post.name', $ctx) ?>
      </div>
      <div class="post-meta">
        <a class="post-time" href="<?= h(url('/post/' . $post['id'])) ?>"><?= time_tag((int)$post['created_at']) ?></a>
        <?php if ((int)$post['edit_count'] > 0): ?><span class="post-edited" title="<?= t('Edited %s', human_time((int)$post['edited_at'])) ?>"><?= icon('edit') ?> <?= t('edited') ?></span><?php endif; ?>
        <?= slot('post.meta', $ctx) ?>      </div>
    </div>
    <span class="post-floor">#<?= (int)$post['floor'] + 1 ?></span>
  </header>
  <div class="post-body">
    <?php if ($post['reply_to']): ?>
      <a class="reply-quote" href="#post-<?= (int)$post['reply_to']['id'] ?>"><?= icon('reply') ?><b><?= h(isset($post['reply_to']['user']) ? user_name($post['reply_to']['user']) : t('deleted')) ?></b><span><?= h($post['reply_to']['excerpt']) ?></span></a>
    <?php endif; ?>
    <?php if ($deleted): ?>
      <div class="post-content muted"><em><?= t('This reply was deleted.') ?></em></div>
      <?php if (is_mod()): /* the staff can read what was deleted, folded away: pictures of a deleted post stay out of the page */ ?>
        <details class="post-deleted"><summary><?= t('Show what was deleted') ?></summary><div class="post-content" dir="auto"><?= raw($post['body_html']) ?></div></details>
      <?php endif; ?>
    <?php else: ?>
      <div class="post-content" dir="auto"><?= raw($post['body_html']) ?></div>
    <?php endif; ?>
    <?php if ((int)$post['floor'] === 0 && !empty($topic['tags'])): ?><div class="post-tags"><?php foreach ($topic['tags'] as $tg): ?><?= tag_badge($tg) ?><?php endforeach; ?></div><?php endif; ?>
    <?= slot('post.content_after', $ctx) ?>
    <footer class="post-actions" data-slot="post.actions">
      <?php foreach ($actions as $a): ?><?= raw($a['html'] ?? '') ?><?php endforeach; ?>    </footer>
  </div>
</article>
<?= slot('post.after', $ctx) ?>
