<?php

use Kanboard\Core\Security\Role;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Event\GenericEvent;
use Kanboard\Model\CommentModel;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\Notifications\Controller\SubscriptionController;
use Kanboard\Plugin\Notifications\Job\NotificationJob;
use Kanboard\Plugin\Notifications\Model\SubscriptionModel as Preferences;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$core = realpath($argv[1] ?? '');
if (!$core || !is_file($core.'/app/common.php') || !is_file($core.'/plugins/Notifications/Plugin.php')) {
    throw new RuntimeException('Pass a Plan checkout with the plugin installed at plugins/Notifications (or a Kanboard checkout with --upstream-kanboard).');
}

$upstream = ($argv[2] ?? '') === '--upstream-kanboard';
$nativeMention = function ($username) use ($upstream) {
    return $upstream ? '@'.$username : '@'.ucfirst($username).' ('.$username."@example.test)\u{200B}";
};
$mentionLink = function ($username, $userId) use ($nativeMention) {
    return '['.$nativeMention($username).'](https://plan.example.test/user/profile/'.$userId.')';
};

define('DB_DRIVER', 'sqlite');
define('DB_FILENAME', ':memory:');
$smtpPort = getenv('PLAN_NOTIFICATIONS_TEST_SMTP_PORT');
if ($smtpPort) {
    define('MAIL_TRANSPORT', 'smtp');
    define('MAIL_SMTP_HOSTNAME', '127.0.0.1');
    define('MAIL_SMTP_PORT', (int) $smtpPort);
}
require $core.'/app/common.php';

function same($expected, $actual, $label)
{
    if ($expected !== $actual) {
        throw new RuntimeException($label.': expected '.var_export($expected, true).', got '.var_export($actual, true));
    }
}

same(NotificationJob::class, get_class($container['notificationJob']), 'notification job registered by the plugin loader');
$email = new class {
    public $messages = [];
    public $transport;

    public function send($address, $name, $subject, $body)
    {
        $this->messages[$address][] = [$subject, $body];
        if ($this->transport !== null) {
            $this->transport->send($address, $name, $subject, $body);
        }
    }

    public function getTransport($name)
    {
        return $this->transport->getTransport($name);
    }
};
if ($smtpPort) {
    $email->transport = $container['emailClient'];
    unset($container['emailClient']);
}
$container['emailClient'] = $email;

$users = [];
foreach (['author', 'watcher', 'muted', 'other', 'assignee', 'groupwatcher', 'legacy', 'mentioned', 'silent'] as $name) {
    $user = $container['userModel']->create([
        'username' => $name,
        'name' => ucfirst($name),
        'email' => $name.'@example.test',
        'role' => $name === 'author' ? Role::APP_ADMIN : Role::APP_USER,
    ]);
    $users[$name] = $user;
    $profileFilter = in_array($name, ['assignee', 'groupwatcher', 'mentioned'], true)
        ? (string) Preferences::PROFILE_NO_TASKS : ($name === 'legacy' ? 1 : 4);
    $container['userNotificationModel']->saveSettings($user, [
        'notification_types' => $name === 'silent' ? [] : ['web' => true] + ($name === 'watcher' ? ['email' => true] : []),
        'notifications_filter' => $profileFilter,
    ]);
}

$project = $container['projectModel']->create(['name' => 'Notification integration'], $users['author'], true);
foreach (['watcher', 'muted', 'assignee', 'legacy', 'mentioned', 'silent'] as $name) {
    $container['projectUserRoleModel']->addUser($project, $users[$name], Role::PROJECT_MEMBER);
}
$group = $container['groupModel']->create('Notification group');
$container['groupMemberModel']->addUser($group, $users['groupwatcher']);
$container['projectGroupRoleModel']->addGroup($project, $group, Role::PROJECT_VIEWER);
$container['userSession']->initialize($container['userModel']->getById($users['author']));
$baseUrl = 'http://127.0.0.1:7000/';
$container['configModel']->save(['application_url' => $baseUrl]);
$container['memoryCache']->flush();

$prefs = $container['subscriptionModel'];
same(false, $prefs->isEnabled($project), 'a new project starts with plugin notifications off');
same(true, $prefs->setEnabled($project, true), 'project opts into plugin notifications');
foreach (['author', 'watcher', 'muted', 'other', 'groupwatcher'] as $name) {
    $prefs->save(Preferences::PROJECT, $project, $users[$name], Preferences::WATCH);
}
$unread = $container['userUnreadNotificationModel'];
$events = function ($name) use ($unread, $users) {
    return array_column($unread->getAll($users[$name]), 'event_name');
};
$clear = function () use ($unread, $users, $email) {
    foreach ($users as $user) {
        $unread->markAllAsRead($user);
    }
    $email->messages = [];
};

$task = $container['taskCreationModel']->create([
    'project_id' => $project,
    'title' => 'Notification test task',
    'owner_id' => $users['legacy'],
    'description' => "@Watcher (watcher@example.test)\u{200B} please review with @Silent (silent@example.test)\u{200B} and @Other (other@example.test)\u{200B}",
]);
same(Preferences::SUBSCRIBE, $prefs->get(Preferences::TASK, $task, $users['author']), 'creator automatically subscribed');
same(Preferences::SUBSCRIBE, $prefs->get(Preferences::TASK, $task, $users['legacy']), 'initial assignee automatically subscribed');
same(Preferences::SUBSCRIBE, $prefs->get(Preferences::TASK, $task, $users['watcher']), 'task mention automatically subscribes');
same(Preferences::SUBSCRIBE, $prefs->get(Preferences::TASK, $task, $users['silent']), 'mention subscribes even without a delivery channel');
same(Preferences::INHERIT, $prefs->get(Preferences::TASK, $task, $users['other']), 'mention does not subscribe a nonmember');
same([TaskModel::EVENT_USER_MENTION], $events('watcher'), 'native task mention and watch coalesce');
same([TaskModel::EVENT_CREATE], $events('groupwatcher'), 'project watch works with No tasks by default, including group viewers');
same([TaskModel::EVENT_CREATE], $events('legacy'), 'initial assignee gets one notification');
same([], $events('author'), 'no self notification even when watching');
same([], $events('other'), 'no delivery without membership');
same([], $events('silent'), 'subscription does not enable a delivery channel');
same(1, count($email->messages['watcher@example.test'] ?? []), 'one notification email');
$clear();

$prefs->save(Preferences::TASK, $task, $users['muted'], Preferences::MUTE);
$prefs->save(Preferences::TASK, $task, $users['legacy'], Preferences::UNSUBSCRIBE);
$comment = function ($body, $name = 'author', $visibility = Role::APP_USER) use ($container, $task, $users) {
    $container['userSession']->initialize($container['userModel']->getById($users[$name]));
    return $container['commentModel']->create([
        'task_id' => $task, 'user_id' => $users[$name], 'comment' => $body, 'visibility' => $visibility,
    ]);
};
$expectCommentLink = function ($commentId, $label) use ($email, $task, $project, $baseUrl) {
    $body = $email->messages['watcher@example.test'][0][1] ?? '';
    $taskUrl = $baseUrl.'?controller=TaskViewController&amp;action=show&amp;task_id='.$task;
    $boardUrl = $baseUrl.'?controller=BoardViewController&amp;action=show&amp;project_id='.$project;
    same(true, strpos($body, 'href="'.$taskUrl.'#comment-'.$commentId.'"') !== false, $label);
    same(true, strpos($body, 'href="'.$taskUrl.'"') !== false, 'task link is preserved');
    same(true, strpos($body, 'href="'.$boardUrl.'"') !== false, 'board link is preserved');
};
$mentionId = $comment("Hello @Watcher (watcher@example.test)\u{200B}, @Muted (muted@example.test)\u{200B}, @Mentioned (mentioned@example.test)\u{200B}, and @Legacy (legacy@example.test)\u{200B}");
same([CommentModel::EVENT_USER_MENTION], $events('watcher'), 'overlapping subscriptions and inline mention coalesce');
same([CommentModel::EVENT_USER_MENTION], $events('muted'), 'mute does not block mention');
same(Preferences::MUTE, $prefs->get(Preferences::TASK, $task, $users['muted']), 'mention preserves mute');
same([CommentModel::EVENT_USER_MENTION], $events('legacy'), 'unsubscribe does not block mention');
same(Preferences::UNSUBSCRIBE, $prefs->get(Preferences::TASK, $task, $users['legacy']), 'mention preserves unsubscribe');
same([CommentModel::EVENT_USER_MENTION], $events('mentioned'), 'mention sends one alert with No tasks by default');
same(Preferences::SUBSCRIBE, $prefs->get(Preferences::TASK, $task, $users['mentioned']), 'comment mention automatically subscribes');
same(1, count($email->messages['watcher@example.test'] ?? []), 'overlap sends a single email');
same(true, strpos($email->messages['watcher@example.test'][0][0], 'mentioned') !== false, 'email describes the mention');
$expectCommentLink($mentionId, 'mention email links to its comment');
$clear();

$comment($nativeMention('watcher').($upstream ? " and @Watcher (watcher@example.test)\u{200B}" : '').' please review');
same([CommentModel::EVENT_USER_MENTION], $events('watcher'), 'separate native comment mention is suppressed');
$clear();

if (!$upstream) {
    $link = $mentionLink('watcher', $users['watcher']);
    $id = $comment($link.' whats up? Another mention: '.$link);
    same([CommentModel::EVENT_USER_MENTION], $events('watcher'), 'linked mentions coalesce with the watch and native mention');
    same(1, count($email->messages['watcher@example.test'] ?? []), 'repeated linked mentions send one email');
    $expectCommentLink($id, 'linked mention email jumps to the comment');
    $clear();
}

$comment("Restricted @Watcher (watcher@example.test)\u{200B} and @Assignee (assignee@example.test)\u{200B}", 'author', Role::APP_ADMIN);
same([], $events('watcher'), 'no restricted comment notification despite watch and mention');
same([], $email->messages, 'no restricted comment email');
same(Preferences::INHERIT, $prefs->get(Preferences::TASK, $task, $users['assignee']), 'a hidden mention does not subscribe the recipient');
$clear();

$commentId = $comment('Ordinary comment', 'assignee');
same(Preferences::INHERIT, $prefs->get(Preferences::TASK, $task, $users['assignee']), 'commenting alone does not subscribe');
same([CommentModel::EVENT_CREATE], $events('mentioned'), 'a mention subscriber gets later activity without a project watch');
same([CommentModel::EVENT_CREATE], $events('legacy'), 'unsubscribe preserves the existing all-tasks filter');
same([], $events('muted'), 'mute blocks ordinary activity');
$expectCommentLink($commentId, 'new comment email links to its comment');
$clear();

$comment("@Assignee (assignee@example.test)\u{200B} noting this for myself", 'assignee');
same(Preferences::INHERIT, $prefs->get(Preferences::TASK, $task, $users['assignee']), 'self-mention does not subscribe');
$clear();

$container['userSession']->initialize($container['userModel']->getById($users['author']));
same(true, $container['taskModificationModel']->update([
    'id' => $task, 'owner_id' => $users['assignee'], 'title' => 'Updated title and assignment',
]), 'assignment with other edits');
same(Preferences::SUBSCRIBE, $prefs->get(Preferences::TASK, $task, $users['assignee']), 'assignee automatically subscribed');
same([TaskModel::EVENT_UPDATE], $events('assignee'), 'assignment with other edits is notified once with No tasks by default');
$clear();

$prefs->save(Preferences::TASK, $task, $users['assignee'], Preferences::UNSUBSCRIBE);
$comment('An update after the assignee unsubscribed');
same([], $events('assignee'), 'No tasks by default does not fall back to ordinary alerts for assigned tasks');
$prefs->save(Preferences::TASK, $task, $users['assignee'], Preferences::SUBSCRIBE);
$clear();

$container['groupMemberModel']->removeUser($group, $users['groupwatcher']);
$container['userNotificationModel']->saveSettings($users['watcher'], [
    'notification_types' => ['email' => true], 'notifications_filter' => 4,
]);
$container['taskStatusModel']->close($task);
same([TaskModel::EVENT_CLOSE], $events('assignee'), 'task subscription alone gets close');
same([], $events('watcher'), 'email-only has no unread entry');
same(1, count($email->messages['watcher@example.test'] ?? []), 'email-only gets close notification');
same([], $events('groupwatcher'), 'a removed group member no longer receives updates');

$taskData = $container['taskFinderModel']->getDetails($task);
$projectData = $container['projectModel']->getById($project);
$template = $container['template'];
$profileSettings = $container['userNotificationModel']->readSettings($users['assignee']);
same(Preferences::PROFILE_NO_TASKS, (int) $profileSettings['notifications_filter'], 'the existing profile save path persists No tasks by default');
$renderProfile = function () use ($container, $template, $users, $profileSettings) {
    return $template->render('user_view/notifications', [
        'user' => $container['userModel']->getById($users['assignee']),
        'types' => $container['userNotificationTypeModel']->getTypes(),
        'notifications' => $profileSettings,
        'filters' => $container['userNotificationFilterModel']->getFilters(),
        'projects' => [],
    ]);
};
$profileForm = $renderProfile();
same(true, strpos($profileForm, 'No tasks by default') !== false, 'profile form renders the new option');
same(true, preg_match('/name="notifications_filter"[^>]*value="'.Preferences::PROFILE_NO_TASKS.'"[^>]*checked="checked"/', $profileForm) === 1, 'saved profile option renders as selected');
same(true, strpos($profileForm, 'All tasks') !== false, 'the existing profile options remain available');
$renderTask = function () use ($template, $taskData) {
    return $template->hook->render('template:task:sidebar:information', ['task' => $taskData]);
};
$renderProject = function () use ($template, $projectData) {
    return $template->hook->render('template:project-header:view-switcher', ['project' => $projectData, 'filters' => ['search' => '']]);
};
same(true, strpos($renderTask(), 'preference=mute') !== false, 'task menu renders');
same(true, strpos($renderTask(), 'csrf_token=') !== false, 'task menu links carry a CSRF token');
same(false, strpos($renderProject(), 'plan-notifications'), 'project menu waits for bootstrap');
// Bootstrap twice, as a queue worker does for consecutive jobs.
$container['dispatcher']->dispatch(new Symfony\Contracts\EventDispatcher\Event(), 'app.bootstrap');
$container['dispatcher']->dispatch(new Symfony\Contracts\EventDispatcher\Event(), 'app.bootstrap');
$projectMenu = $renderProject();
same(true, strpos($projectMenu, 'preference=watch') !== false, 'project menu renders');
same(1, substr_count($projectMenu, 'class="plan-notifications"'), 'project menu is attached once');
same(true, strpos($projectMenu, '<li class="plan-notifications"') > strrpos($projectMenu, 'class="view-'), 'project menu follows other view links');

$warning = 'Email and web notifications are off.';
$settingsLink = $container['helper']->url->href('UserViewController', 'notifications', ['user_id' => $users['silent']]);
foreach (['task' => $renderTask, 'project' => $renderProject] as $scope => $renderMenu) {
    $container['userSession']->initialize($container['userModel']->getById($users['silent']));
    $menu = $renderMenu();
    same(true, strpos($menu, $warning) !== false, $scope.' menu warns when both channels are off');
    same(true, strpos($menu, 'href="'.$settingsLink.'"') !== false, $scope.' warning links to the current user settings');
    same(true, strpos($menu, 'preference=inherit') !== false, $scope.' preferences remain available without a channel');

    foreach (['watcher' => 'email', 'assignee' => 'web'] as $name => $channel) {
        $container['userSession']->initialize($container['userModel']->getById($users[$name]));
        same(false, strpos($renderMenu(), $warning), $scope.' menu does not warn with '.$channel.' enabled');
    }
}
$asUser = function ($name) use ($container, $users) {
    $container['userSession']->initialize($container['userModel']->getById($users[$name]));
};

$otherProject = $container['projectModel']->create(['name' => 'Other project'], $users['author'], true);
same(false, $prefs->isEnabled($otherProject), 'enabling one project does not enable another');
$excluded = 'Your profile only allows notifications from other projects.';
$container['userNotificationModel']->saveSettings($users['watcher'], [
    'notification_types' => ['email' => true], 'notifications_filter' => 4, 'notification_projects' => [$otherProject => true],
]);
$asUser('watcher');
same(true, strpos($renderTask(), $excluded) !== false, 'task menu warns when the profile excludes the project');
same(true, strpos($renderProject(), $excluded) !== false, 'project menu warns when the profile excludes the project');
$clear();
$comment('Comment in a project excluded by the profile');
same([], $email->messages['watcher@example.test'] ?? [], 'subscriptions and project watches respect the profile project list');
$comment("@Watcher (watcher@example.test)\u{200B} mentions still arrive");
same(1, count($email->messages['watcher@example.test'] ?? []), 'mentions bypass the profile project list');
$clear();
$container['userNotificationModel']->saveSettings($users['watcher'], [
    'notification_types' => ['email' => true], 'notifications_filter' => 4,
]);
$asUser('watcher');
same(false, strpos($renderTask(), $excluded), 'no project list warning without a project list');

$watchHint = 'You watch all activity in this project';
$prefs->save(Preferences::TASK, $task, $users['watcher'], Preferences::UNSUBSCRIBE);
same(true, strpos($renderTask(), $watchHint) !== false, 'unsubscribed task explains the project watch');
$prefs->save(Preferences::TASK, $task, $users['watcher'], Preferences::SUBSCRIBE);
same(false, strpos($renderTask(), $watchHint), 'subscribed task has no project watch hint');
$asUser('legacy');
same(true, strpos($renderTask(), 'Your profile notification rules match this task') !== false, 'unsubscribed task explains the matching profile rule');
$asUser('assignee');
$prefs->save(Preferences::TASK, $task, $users['assignee'], Preferences::UNSUBSCRIBE);
same(false, strpos($renderTask(), 'plan-notifications-warning'), 'No tasks by default has no profile rule hint');
$prefs->save(Preferences::TASK, $task, $users['assignee'], Preferences::SUBSCRIBE);

$container['userModel']->update(['id' => $users['muted'], 'email' => '']);
$asUser('muted');
$container['userNotificationModel']->saveSettings($users['muted'], ['notification_types' => ['email' => true, 'web' => true]]);
same(true, strpos($renderProject(), 'so you only get web notifications') !== false, 'menu warns that email has no address');
$container['userNotificationModel']->saveSettings($users['muted'], ['notification_types' => ['email' => true]]);
same(true, strpos($renderTask(), 'so you get no notifications') !== false, 'menu warns that email-only has no address');
$container['userModel']->update(['id' => $users['muted'], 'email' => 'muted@example.test']);
$container['userNotificationModel']->saveSettings($users['muted'], ['notification_types' => ['web' => true]]);

$container['userSession']->initialize($container['userModel']->getById($users['author']));
$container['userNotificationModel']->saveSettings($users['author'], [
    'notification_types' => ['email' => true, 'web' => true], 'notifications_filter' => 4,
]);
same(false, strpos($renderTask(), $warning), 'task menu does not warn with both channels enabled');
same(false, strpos($renderProject(), $warning), 'project menu does not warn with both channels enabled');

// The recipient's language can differ from the language of the request that triggered the email.
$container['userModel']->update(['id' => $users['watcher'], 'language' => 'de_DE']);
$clear();
$germanComment = $comment('German recipient');
$expectCommentLink($germanComment, 'German comment email still jumps to the comment');
same(true, strpos($email->messages['watcher@example.test'][0][1], '>Kommentar ansehen</a>') !== false, 'ordinary comment link uses recipient language');
$clear();
$germanMention = $comment("@Watcher (watcher@example.test)\u{200B} please review");
$expectCommentLink($germanMention, 'German mention email still jumps to the comment');
same(true, strpos($email->messages['watcher@example.test'][0][1], '>Kommentar ansehen</a>') !== false, 'mention email link uses recipient language');

$container['userModel']->update(['id' => $users['author'], 'language' => 'de_DE']);
$container['userSession']->initialize($container['userModel']->getById($users['author']));
$container['dispatcher']->dispatch(new Symfony\Contracts\EventDispatcher\Event(), 'app.bootstrap');
same(true, strpos($renderTask(), 'Aufgabenbenachrichtigungen') !== false, 'German task menu');
same(true, strpos($renderProject(), 'Alle Aktivitäten') !== false, 'German project menu');
same(true, strpos($renderProfile(), 'Standardmäßig keine Aufgaben') !== false, 'German profile option');

$container['userModel']->update(['id' => $users['watcher'], 'language' => 'en_US']);
$clear();
$comment('English recipient');
same(true, strpos($email->messages['watcher@example.test'][0][1], '>View comment</a>') !== false, 'English recipient gets English link despite German session');

$container['userModel']->update(['id' => $users['watcher'], 'language' => '']);
$container['configModel']->save(['application_language' => 'de_DE']);
$container['memoryCache']->flush();
$clear();
$comment('Recipient without a language preference');
same(true, strpos($email->messages['watcher@example.test'][0][1], '>Kommentar ansehen</a>') !== false, 'comment link falls back to application language');

$container['userModel']->update(['id' => $users['assignee'], 'name' => '<img src=x onerror=alert(1)>']);
$clear();
$comment('Comment by a user with HTML in their name', 'assignee');
$body = $email->messages['watcher@example.test'][0][1] ?? '';
same(true, strpos($body, '&lt;img src=x onerror=alert(1)&gt;') !== false, 'comment email escapes the author name');
same(false, strpos($body, '<img src=x'), 'comment email contains no raw author HTML');
$asUser('author');

// Capture redirects instead of exiting the test process.
unset($container['response']);
$response = new class {
    public $url = null;

    public function redirect($url)
    {
        $this->url = $url;
    }
};
$container['response'] = $response;
$request = function (array $query, $post = null) use ($container) {
    unset($container['request']);
    $container['request'] = new Request(
        $container, ['REQUEST_METHOD' => $post === null ? 'GET' : 'POST'], $query + ['plugin' => 'Notifications'], $post ?? []
    );
};
$request(['task_id' => $task, 'project_id' => $project]);
same(false, strpos($renderProject(), 'plan-notifications'), 'project control is hidden on task pages');
same(true, strpos($renderTask(), 'preference=mute') !== false, 'task control remains available on task pages');

$controller = new SubscriptionController($container);
$token = $container['token']->getCSRFToken();
$rejected = [
    'missing CSRF token' => ['task_id' => $task, 'preference' => Preferences::MUTE],
    'invalid CSRF token' => ['task_id' => $task, 'preference' => Preferences::MUTE, 'csrf_token' => 'invalid'],
    'unknown preference' => ['task_id' => $task, 'preference' => Preferences::WATCH, 'csrf_token' => $token],
];
foreach ($rejected as $label => $query) {
    $request($query);
    try {
        $controller->task();
        throw new RuntimeException('Invalid save should have been forbidden: '.$label);
    } catch (AccessForbiddenException $e) {
        same(null, $response->url, 'invalid save: '.$label);
    }
}
$request(['task_id' => $task, 'preference' => Preferences::MUTE, 'csrf_token' => $token]);
$controller->task();
same(true, strpos((string) $response->url, 'task_id='.$task) !== false, 'task save returns to the task');
same(Preferences::MUTE, $prefs->get(Preferences::TASK, $task, $users['author']), 'CSRF-protected link saves task preference');

$request(['project_id' => $project, 'preference' => Preferences::WATCH, 'view' => 'TaskListController', 'csrf_token' => $token]);
$controller->project();
same(true, strpos((string) $response->url, 'TaskListController') !== false, 'project save returns to the current view');
same(Preferences::WATCH, $prefs->get(Preferences::PROJECT, $project, $users['author']), 'CSRF-protected link saves project preference');
$request(['project_id' => $project, 'preference' => Preferences::INHERIT, 'view' => 'https://example.test/', 'csrf_token' => $token]);
$controller->project();
same(true, strpos((string) $response->url, 'BoardViewController') !== false, 'unknown views return to the board');

$renderSettings = function () use ($template, $projectData) {
    return $template->render('project_view/notifications', ['project' => $projectData, 'notifications' => [], 'types' => []]);
};
$checkbox = 'name="plan_notifications_enabled" value="1"';
$container['memoryCache']->flush();
$settingsPage = $renderSettings();
same(true, strpos($settingsPage, $checkbox.' checked') !== false, 'project manager sees the enabled switch');
same(true, strpos($settingsPage, 'plan-notifications-status-on') !== false, 'settings show the On status');
same(true, strpos($settingsPage, 'plan-notifications-settings') < strpos($settingsPage, 'plan-notifications-section-title'), 'opt-in card comes before core project-wide methods');
$settingsQuery = ['project_id' => $project];
foreach (['GET' => null, 'POST without CSRF' => []] as $label => $post) {
    $request($settingsQuery + ['csrf_token' => $token], $post);
    try {
        $controller->updateProjectSettings();
        throw new RuntimeException('Project settings save should have been forbidden: '.$label);
    } catch (AccessForbiddenException $e) {
        same(true, $prefs->isEnabled($project), 'invalid settings request leaves opt-in intact');
    }
}

$asUser('watcher');
$container['memoryCache']->flush();
same(false, strpos($renderSettings(), $checkbox), 'project members cannot see the settings switch');
$request($settingsQuery, ['csrf_token' => $container['token']->getCSRFToken()]);
try {
    $controller->updateProjectSettings();
    throw new RuntimeException('Project member must not be able to change opt-in.');
} catch (AccessForbiddenException $e) {
    same(true, $prefs->isEnabled($project), 'member cannot disable plugin notifications');
}

$asUser('author');
$container['memoryCache']->flush();
$token = $container['token']->getCSRFToken();
$request($settingsQuery, ['csrf_token' => $token]);
$controller->updateProjectSettings();
same(false, $prefs->isEnabled($project), 'unchecked switch disables plugin notifications');
same(false, strpos($renderSettings(), $checkbox.' checked'), 'settings show the switch is off');
same(false, strpos($renderTask(), 'plan-notifications'), 'off hides task controls');
same(false, strpos($renderProject(), 'plan-notifications'), 'off hides the project bell');
foreach ([
    'task' => ['task_id' => $task, 'preference' => Preferences::SUBSCRIBE],
    'project' => ['project_id' => $project, 'preference' => Preferences::WATCH],
] as $method => $query) {
    $request($query + ['csrf_token' => $token]);
    try {
        $controller->$method();
        throw new RuntimeException('Preference save should be forbidden for a project that is off.');
    } catch (AccessForbiddenException $e) {
        same(Preferences::MUTE, $prefs->get(Preferences::TASK, $task, $users['author']), 'disabled project preserves stored preferences');
    }
}

$prefs->save(Preferences::TASK, $task, $users['legacy'], Preferences::MUTE);
$container['userNotificationModel']->saveSettings($users['watcher'], [
    'notification_types' => ['web' => true, 'email' => true], 'notifications_filter' => 4,
]);
$clear();
$offComment = $comment('Plain comment while off');
same([CommentModel::EVENT_CREATE], $events('legacy'), 'a saved mute does not override native profile alerts');
same([], $events('mentioned'), 'a saved subscription sends nothing while off');
same([], $email->messages, 'a saved watch sends nothing while off');
$clear();
$bareMention = $nativeMention('watcher');
$nativeComments = ['leading bare' => $bareMention.' whats up?'];
if (!$upstream) {
    $link = $mentionLink('watcher', $users['watcher']);
    $nativeComments += [
        'inline bare' => 'hallo '.$bareMention,
        'leading linked' => $link.' whats up?',
        'inline linked' => 'hallo '.$link,
    ];
}
foreach ($nativeComments as $shape => $body) {
    $comment($body);
    same([CommentModel::EVENT_USER_MENTION], $events('watcher'), "$shape native comment mention sends one web alert");
    same(1, count($email->messages['watcher@example.test'] ?? []), "$shape native comment mention sends one email");
    same(false, strpos($email->messages['watcher@example.test'][0][1], '#comment-'), 'native email has no plugin comment link');
    $clear();
}
if (!$upstream) {
    $comment($link.' restricted', 'author', Role::APP_ADMIN);
    same([], $events('watcher'), 'native linked mention respects comment visibility');
    same([], $email->messages, 'native linked mention sends no restricted comment email');
    $clear();
}

$offTask = $container['taskCreationModel']->create([
    'project_id' => $project,
    'title' => 'Created while off',
    'owner_id' => $users['assignee'],
    'description' => $upstream ? $nativeMention('mentioned').' native mention'
        : 'hallo '.$mentionLink('mentioned', $users['mentioned']),
]);
same([TaskModel::EVENT_USER_MENTION], $events('mentioned'), 'native task mentions still deliver');
same([], $prefs->getAll(Preferences::TASK, $offTask), 'creator, assignee and mentioned user are not auto-subscribed while off');
$clear();
$queuedEvent = new GenericEvent([
    'task' => $container['taskFinderModel']->getDetails($offTask),
    'comment' => ['id' => $offComment, 'comment' => "@Watcher (watcher@example.test)\u{200B} queued"],
]);
$queuedCreation = $container['notificationJob']->withParams($queuedEvent, CommentModel::EVENT_CREATE);

$container['projectUserRoleModel']->addUser($project, $users['groupwatcher'], Role::PROJECT_MANAGER);
$asUser('groupwatcher');
$container['memoryCache']->flush();
same(true, strpos($renderSettings(), $checkbox) !== false, 'a non-admin project manager can see the switch');
$request($settingsQuery, ['csrf_token' => $container['token']->getCSRFToken(), 'plan_notifications_enabled' => '1']);
$controller->updateProjectSettings();
same(true, $prefs->isEnabled($project), 'project manager can opt back in');
same(false, $prefs->isEnabled($otherProject), 'the other project remains off');
same(true, strpos($renderTask(), 'preference=mute') !== false, 'task menu returns when re-enabled');
same(Preferences::MUTE, $prefs->get(Preferences::TASK, $task, $users['legacy']), 're-enabling restores saved mute');
same([], $prefs->getAll(Preferences::TASK, $offTask), 're-enabling does not backfill subscriptions');
$asUser('author');
$queuedCreation->execute(...$queuedCreation->getJobParams());
$queuedEvent['mention'] = $container['userModel']->getById($users['watcher']);
$queuedMention = $container['notificationJob']->withParams($queuedEvent, CommentModel::EVENT_USER_MENTION);
$queuedMention->execute(...$queuedMention->getJobParams());
same(1, count($email->messages['watcher@example.test'] ?? []), 'queued creation and native mention stay on the original path after opt-in');
same(false, strpos($email->messages['watcher@example.test'][0][1], '#comment-'), 'queued native mention uses the native template');

session_write_close();
echo "Plan Notifications integration checks passed.\n";
