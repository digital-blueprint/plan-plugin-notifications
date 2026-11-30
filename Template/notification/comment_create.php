<?php if (!isset($plan_notifications_comment_link_label)):
    echo $this->render('kanboard:notification/comment_create', compact('task', 'comment'));
    return;
endif ?>
<html>
<body>
<h2><?= $this->text->e($task['title']) ?> (#<?= $task['id'] ?>)</h2>

<?php if (! empty($comment['username'])): ?>
    <h3><?= t('New comment posted by %s', $comment['name'] ?: $comment['username']) ?></h3>
<?php else: ?>
    <h3><?= t('New comment') ?></h3>
<?php endif ?>

<?= $this->text->markdown($comment['comment'], true) ?>

<?= $this->render('Notifications:notification/comment_link', ['task' => $task, 'comment' => $comment, 'label' => $plan_notifications_comment_link_label]) ?>
<?= $this->render('notification/footer', ['task' => $task]) ?>
</body>
</html>
