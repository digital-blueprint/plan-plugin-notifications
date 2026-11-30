<div class="page-header">
    <h2><?= t('Notifications') ?></h2>
</div>

<?php if ($this->user->hasProjectAccess('ProjectViewController', 'updateNotifications', $project['id'])): ?>
    <?= $this->hook->render('template:notifications:project-settings', ['project' => $project]) ?>
<?php endif ?>

<?php // Core's project-wide methods, under their own heading so their alert isn't read as part of the opt-in. ?>
<h3 class="plan-notifications-section-title"><?= t('Project-wide notification methods') ?></h3>
<?php if (empty($types)): ?>
    <p class="alert"><?= t('No plugin has registered a project notification method. You can still configure individual notifications in your user profile.') ?></p>
<?php else: ?>
    <form method="post" action="<?= $this->url->href('ProjectViewController', 'updateNotifications', ['project_id' => $project['id']]) ?>" autocomplete="off">
        <?= $this->form->csrf() ?>

        <h4><?= t('Notification methods:') ?></h4>
        <?= $this->form->checkboxes('notification_types', $types, $notifications) ?>

        <div class="form-actions">
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
            <?= t('or') ?>
            <?= $this->url->link(t('cancel'), 'ProjectViewController', 'show', ['project_id' => $project['id']]) ?>
        </div>
    </form>
<?php endif ?>
