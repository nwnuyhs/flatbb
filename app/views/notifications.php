<?php /** Notification list with delete: one, the ticked ones, or all. Variables: rows, pagination */ ?>
<div class="notifications">
  <div class="notif-head">
    <h1><?= t('Notifications') ?></h1>
    <?php if ($rows !== []): ?>
    <div class="notif-tools">
      <label class="notif-check-all"><input type="checkbox" data-check-all="notif-selected" aria-label="<?= t('Select all') ?>"> <?= t('Select all') ?></label>
      <form id="notif-selected" method="post" action="<?= h(url('/notifications/delete')) ?>" data-ajax class="inline"><?= csrf_field() ?><button type="submit" class="btn btn-sm"><?= icon('trash') ?><?= t('Delete selected') ?></button></form>
      <form method="post" action="<?= h(url('/notifications/delete')) ?>" data-ajax data-confirm="<?= t('Delete all your notifications? This cannot be undone.') ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="all" value="1"><button type="submit" class="btn btn-sm btn-ghost"><?= t('Delete all') ?></button></form>
    </div>
    <?php endif; ?>
  </div>
  <?php if ($rows === []): ?><div class="empty"><?= icon('bell') ?><p><?= t('No notifications yet.') ?></p></div><?php endif; ?>
  <div class="notif-list">
  <?php $kinds = (array)hook('notification.kinds', ['reply' => ['reply', t('replied')], 'mention' => ['user', t('mentioned you')], 'like' => ['heart', t('liked your post')], 'system' => ['info', ''], 'review_approved' => ['check', t('approved your post')], 'review_rejected' => ['x', t('did not approve your post')], 'review_waiting' => ['clock', t('posted something that waits for review')]], []); ?>
  <?php foreach ($rows as $n): [$ic, $verb] = $kinds[$n['kind']] ?? ['info', $n['kind']]; ?>
    <div class="notif-row<?= (int)$n['is_read'] ? '' : ' is-unread' ?>" id="notif-<?= (int)$n['id'] ?>">
      <input class="notif-check" type="checkbox" name="ids[]" value="<?= (int)$n['id'] ?>" form="notif-selected" aria-label="<?= t('Select') ?>">
      <a class="notif<?= (int)$n['is_read'] ? '' : ' unread' ?>" href="<?= h($n['url'] ?: '#') ?>">
        <span class="notif-icon"><?= icon($ic) ?></span>
        <span class="notif-body">
          <span class="notif-title"><?php if ($n['from']): ?><b dir="auto"><?= h(user_name($n['from'])) ?></b> <?php endif; ?><?= h($verb) ?><?php if ($n['topic']): ?> · <em><?= h(cut($n['topic']['title'], 60)) ?></em><?php endif; ?></span>
          <?php if ($n['content'] !== ''): ?><span class="notif-excerpt"><?= h(cut((string)$n['content'], 140)) ?></span><?php endif; ?>
        </span>
        <span class="notif-time"><?= time_tag((int)$n['created_at']) ?></span>
      </a>
      <form method="post" action="<?= h(url('/notifications/delete')) ?>" data-ajax class="notif-del"><?= csrf_field() ?><input type="hidden" name="ids[]" value="<?= (int)$n['id'] ?>"><button type="submit" class="icon-btn" title="<?= t('Delete') ?>" aria-label="<?= t('Delete') ?>"><?= icon('x') ?></button></form>
    </div>
  <?php endforeach; ?>
  </div>
  <?= raw($pagination) ?>
</div>
