# ADR 0084: Alerts to admins, trying failed jobs again, and SMS limits

- **Status:** Accepted
- **Date:** 2026-12-30

## Context

Four messages to members turned away at the door failed in the queue, and nobody would have known without opening Health (ADR 0083). Admins could see that a job had failed, but do nothing about it. And every text a gym sends is paid for by the platform, with nothing to stop one gym from sending thousands. Both matter once real gyms and a real SMS account are connected.

## Decision

- **`health:check` looks for problems every five minutes:** jobs that failed in the last 24 hours, jobs waiting for more than five minutes or a queue that can't be reached, a scheduled job that failed or is late (the nightly backup included), and SMS that don't go out (five or more failed in an hour, and more than were sent). It keeps when each began and ended, and names no gym or person.
- **Every admin sees them** in a bar across the admin panel, until a check finds them over.
- **Full admins are texted,** from 07:00 to 21:00 in Addis Ababa: once when a problem begins, and once a day while it lasts. One that is back within an hour of a text waits for that hour. Each can turn the texts off on their profile. They are sent at once and not through the queue, since the queue may be the problem.
- **`/health` tells a service outside** only `ok` (200) or `not ok` (503), and is not ok when nothing has checked for 15 minutes. It isn't `/up`, which hosts use to restart the app: a failed job is no reason to.
- **Full admins try failed jobs again, or remove them,** by kind, and both are logged. Only those of the last 24 hours are tried, as a reminder is no use the day after, and never a sign-in code or a password link. One that can't be read any more, because what it needs is gone, is left there and said so, and the others go. Failed jobs are deleted after 30 days, since they can hold a name or a phone.
- **Each gym's SMS are counted by month,** where the gym is, in parts as providers charge: 160 characters for plain Latin text and 70 for Amharic, a little fewer in each part of a longer text.
  - Texts to its members, staff and leads count. Sign-in codes, password links, invites and the platform's own messages to owners don't.
- **A platform plan may limit SMS a month,** as it does members, branches and staff, and an extra gives one gym more. No plan has a limit until an admin sets one.
  - It counts on a free trial too, unlike the other limits, because each text costs the platform.
  - A plan with gyms on it can't be given less (ADR 0081), except for SMS: fewer apply from the 1st of the next month, and more at once.
- **At the limit, texts are held for good,** not sent late. What also goes to the app still does. Payment links and telling a member that their details will be erased always go, and are counted. A text staff write to a lead is refused on the screen instead, so nobody thinks it went.
- **Owners are told at 80% and at the limit,** once each a month, in the inbox and by push. Platform plan shows what was sent, held and allowed, and admins see it in Use.
- **Where it is.** `SystemProblems` and `JobsThatFailed` are in `App\Dashboards`. `SmsChannel` is the one place texts go through; it asks `SmsAllowance`, which `GymSmsAllowance` answers, so the Notifications domain still knows no gyms. The room for a text is taken in one statement before it is sent, and given back if it fails, so two at once can't both take the last one.

## Consequences

- **A text that can't be counted still goes.** Losing messages is worse than a wrong count.
- **A new text to someone at a gym counts by itself.** One that must always go implements `SentPastTheLimit`; use it rarely.
- **A new kind of problem** is added to `SystemProblems`, with its text in `lang/en` and `lang/am` under `sms.problems`.
- **Nothing inside can tell that the whole server is down.** A service outside must watch `/health`, set up when going live.
- **A server that sleeps,** as staging does, makes scheduled jobs late and shows them as problems.
- **Left out:** charging for SMS past the limit by itself, sending held texts later, owners choosing which texts matter most, and alerts by email or about one gym.
