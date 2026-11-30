<section class="plan-notifications-settings">
    <div class="plan-notifications-settings-header">
        <h3><?= t('Task subscriptions and project watches') ?></h3>
        <?php if ($enabled): ?>
            <span class="plan-notifications-status plan-notifications-status-on"><i class="fa fa-check" aria-hidden="true"></i> <?= t('On') ?></span>
        <?php else: ?>
            <span class="plan-notifications-status"><?= t('Off') ?></span>
        <?php endif ?>
    </div>

    <p class="plan-notifications-settings-intro">
        <?= t('Let members subscribe to individual tasks, watch all activity in this project, and get an alert when they are @mentioned anywhere in a comment. Each member’s email and web settings still apply.') ?>
    </p>

    <form method="post" action="<?= $this->url->href('SubscriptionController', 'updateProjectSettings', ['plugin' => 'Notifications', 'project_id' => $project['id']]) ?>">
        <?= $this->form->csrf() ?>
        <label class="plan-notifications-settings-option">
            <input type="checkbox" name="plan_notifications_enabled" value="1"<?= $enabled ? ' checked' : '' ?>>
            <span><?= t('Enable for this project') ?></span>
        </label>
        <p class="form-help plan-notifications-settings-help">
            <?= t('When off, this project uses Plan’s built-in notifications. Saved watches and task preferences are kept.') ?>
        </p>

        <div class="form-actions">
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
            <?= t('or') ?>
            <?= $this->url->link(t('cancel'), 'ProjectViewController', 'show', ['project_id' => $project['id']]) ?>
        </div>
    </form>
</section>
