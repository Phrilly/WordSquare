# High-score nudges

Nudges are disabled until configured. They use Web Push; delivery and timing are
not guaranteed. Players opt in for a single daily lead, and the subscription is
for their current browser or installed web app. iPhone and iPad users must add
the game to their Home Screen and open it there. Players sharing a browser
are treated as the same player when suppressing self-improvement nudges.

## Deployment

1. Serve the game over HTTPS. PHP 8.2 or newer and its curl, mbstring and
   OpenSSL extensions are required. Install the locked dependencies with
   `composer install --no-dev`.
2. Apply `database/highscore-nudges.sql` to the same MySQL database as the game.
3. Generate a VAPID key pair on the server:
   `php -r "require 'vendor/autoload.php'; print_r(Minishlink\WebPush\VAPID::createVapidKeys());"`
   Keep the private key secret and retain the same keys across deployments.
   OpenSSL must be configured for P-256 key generation.
4. Add `$nudgeVapid` to the private `config.php`, using the generated
   `publicKey` and `privateKey`, and a `subject` containing a contact HTTPS URL
   or `mailto:` address. See `config.example.php`.
5. Schedule `php nudge-worker.php` at least once per minute. Score submissions
   attempt delivery immediately; this worker retries temporary failures and
   removes expired records. Monitor its exit status and PHP error log.

The server must be able to make HTTPS requests to the browser vendors' push
services. The app allows supported Google, Mozilla, Apple and Windows push
endpoints only, and does not follow redirects. If deployment is incomplete,
the opt-in offer is not shown and ordinary score saving remains available.

Each lead is associated with a random browser token; only its hash is stored
on the server. Push subscriptions contain browser-provided endpoints and
encryption keys and must be treated as sensitive. They are deleted after
delivery, opt-out or the UTC day ends. Leader ownership records are deleted
after the UTC day ends. These cleanup guarantees depend on the scheduled worker.
Players can use **Turn off nudges** on the leaderboard or revoke website
notification permission in their browser or device settings.

The push provider receives the encrypted message and technical delivery
metadata. Update the site's privacy information before enabling this feature.
When testing, use a real HTTPS deployment and a consenting test device;
notification permissions, Android settings, iOS Home Screen installation,
network access and browser restrictions all affect delivery.

## Focused database tests

Run `tools_test_nudges.php` with `NUDGE_TEST_DSN` pointing to an isolated MySQL
test database and optional `NUDGE_TEST_USER` and `NUDGE_TEST_PASSWORD`. The test
uses temporary tables and covers ties, self-improvements, overtakes and opt-in
races for the main game, Boggle and Sloggle.
