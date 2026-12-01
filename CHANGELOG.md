# Changelog

## [Unreleased]

- Project managers and administrators must now opt each project into Plan Notifications. Projects that stay off use built-in notifications; saved watches and subscriptions are kept but have no effect.
- Added **No tasks by default** in profile notification settings. It turns off default task alerts without disabling subscriptions, project watches, or direct mentions.
- Creating a task and being assigned to it still subscribe you automatically. A direct `@mention` in a new task description or a comment you can see now also subscribes you; posting a comment alone no longer does.
- Direct mentions still send an alert through your enabled channels, but do not override an explicit **Unsubscribed** or **Muted** setting.
- On updated Plan versions, bare and Markdown-linked `@mentions` anywhere in a new comment or task description now send alerts even when a project hasn’t opted in. Opted-in projects still send one mention alert per enabled channel.
- Task and project notification menus now warn, with a link to your notification settings, when:
  - both **Email** and **Web** notifications are off;
  - **Email** is on but your account has no email address;
  - your profile’s project list excludes the project;
  - an **Unsubscribed** task still sends alerts because you watch the project or your profile rules match it.
- Added German translations for notification settings, menus, and comment links in emails.
- Task subscriptions and project watches now respect the profile’s **I only want to receive notifications for these projects** list. Direct mentions still bypass it.
- Fixed: the commenter’s name in new-comment emails was not HTML-escaped.
- README: documented how notifications behave differently with the plugin enabled, and what happens when it is disabled.

## [0.1.0]

- Added a project bell menu for switching between **Participating and @mentions** and **All activity**.
- Added task notification controls: **Default**, **Subscribed**, **Unsubscribed**, and **Muted**. Creating a task, being assigned to it, or commenting on it automatically subscribes active project members unless they have opted out. Existing tasks are not backfilled.
- Project watches and task subscriptions cover new tasks, new comments, assignment changes, and closing or reopening tasks.
- Direct mentions in new tasks and comments bypass mute. Ordinary notifications respect task mute, subscriptions, project watches, and existing profile rules, with at most one alert per enabled channel per action.
- Notifications use Plan’s existing web and email channels and respect project membership and comment visibility. Project-wide integrations and scheduled overdue reminders are unchanged.
- Comment and comment-mention emails include a **View comment** link when Plan’s Application URL is configured.

This release targets the Plan fork, not stock Kanboard. SQLite is covered by integration tests. MySQL and PostgreSQL migration paths are included but not yet verified, and external queue workers have not been verified.
