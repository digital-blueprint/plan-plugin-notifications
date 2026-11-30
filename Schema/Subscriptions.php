<?php

namespace Kanboard\Plugin\Notifications\Schema;

const VERSION = 2;

function version_1(\PDO $pdo)
{
    foreach (['task' => 'tasks', 'project' => 'projects'] as $scope => $parent) {
        $table = 'plan_notification_'.$scope;
        $pdo->exec("CREATE TABLE IF NOT EXISTS $table (
            subject_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            preference VARCHAR(16) NOT NULL,
            PRIMARY KEY (subject_id, user_id),
            FOREIGN KEY (subject_id) REFERENCES $parent(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )");
    }
}

function version_2(\PDO $pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS plan_notification_enabled_project (
        project_id INTEGER NOT NULL PRIMARY KEY,
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
    )');
}
