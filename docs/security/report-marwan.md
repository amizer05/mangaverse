# Marwan's part: T4–T9 and T14

This part covers the risk method, threats T4–T9 and T14, SCA, DAST, logging and the conclusion. Threat numbers follow Amine's STRIDE table. "Before" is commit `a565327`. All tests ran on a local copy on Windows at `127.0.0.1` with test accounts. The tests named below are in `tests/Feature/Security/SecurityTest.php`.

T4–T8 and T14 were measured with the same script before and after the fixes:

```bash
bash docs/security/reproduce.sh before   # or: after
```

The text images show the saved output of the script and the scans. The profile and dashboard images are screenshots of the running app.

## Risk method

Likelihood and impact are each scored Low, Medium or High. The matrix gives the risk level.

| Likelihood | Low impact | Medium impact | High impact |
|---|---|---|---|
| High | Medium | High | Critical |
| Medium | Low | Medium | High |
| Low | Low | Low | Medium |

- **Likelihood** asks how easily an attack works: directly, for anyone who can visit or register (High), only with extra effort or another condition, such as a guessable password or a stolen token (Medium), or only with admin rights (Low).
- **Impact** asks what is lost: account takeover or server control (High), personal data or availability (Medium), or minor information (Low).

After each fix the threat was scored again. The remaining risk is a judgement based on the tests below.

| ID | STRIDE | Threat | Likelihood | Impact | Before | After |
|---|---|---|---|---|---|---|
| T4 | Spoofing | Unlimited password guessing on the API | Medium | High | High | Medium |
| T5 | Spoofing | API tokens never expire and survive a password change | Medium | High | High | Medium |
| T6 | Information disclosure | Birthday and email visible to others | High | Medium | High | Low |
| T7 | Denial of service | Unlimited contact messages and page size | High | Medium | High | Low |
| T8 | Repudiation | No record of failed logins or admin actions | High | Medium | High | Low |
| T9 | Tampering | Dependencies with known vulnerabilities | Medium | High | High | Medium |
| T14 | Spoofing | Email verification not enforced | High | Low | Medium | Low |

T4, T5 and T9 stay Medium because their impact is still High. The fixes only lower the likelihood.

## T4: rate limiting on API login

Commit `3a009d2`. 2 tests.

**Problem.** The website blocks a login after five failures, but the API had no limit.

**Fix.** API login allows five attempts per minute per IP address. Registration has the same limit.

```php
// app/Providers/AppServiceProvider.php
RateLimiter::for('api-login', fn (Request $request) => Limit::perMinute(5)->by($request->ip())
    ->response(function (Request $request, array $headers) {
        event(new Lockout($request));

        return response()->json(['message' => 'Too many login attempts. Please try again later.'], 429, $headers);
    }));
```

**Result.** Of 40 wrong passwords, 5 were checked (422) and 35 were blocked (429). Before, all 40 were checked.

![T4 before](evidence/before/T4.png)
![T4 after](evidence/after/T4.png)

**Remaining risk.** An attacker with many IP addresses gets five attempts per minute from each one.

## T5: API tokens

Commit `42b52dc`. 3 tests.

**Problem.** A stolen token kept working forever, even after the owner changed the password.

**Fix.** Tokens expire after seven days, and a password change deletes all tokens of that user. The code sits in the `User` model, so it covers the website, the API, the admin panel and password resets.

```php
// config/sanctum.php
'expiration' => 60 * 24 * 7, // 7 days

// app/Models/User.php
if ($user->wasChanged('password')) {
    $user->tokens()->delete(); // a stolen API token must not survive a password change
    SecurityLog::write('user.password_changed', ['user_id' => $user->id]);
}
```

**Result.** The old token returned 401 after the password change. Before, it returned 200. A test moves the clock eight days ahead and confirms that the token is then refused (401).

![T5 before](evidence/before/T5.png)
![T5 after](evidence/after/T5.png)

**Remaining risk.** Website sessions on other devices stay active after a password change.

## T6: private profile data

Commit `83b3614`. 1 test.

**Problem.** Visitors could see birthdays, and any logged-in user could read another user's email through `/profile/{id}`.

**Fix.** One rule in the `User` model decides who sees these fields. The API and both profile pages use it.

```php
// app/Models/User.php
public function showsPrivateDataTo(?User $viewer): bool
{
    return $viewer !== null && ($viewer->is($this) || $viewer->isAdmin());
}
```

**Result.** Another user no longer sees the email or birthday. The owner and admins still do.

Profile seen by another user, before and after:

![T6 before](evidence/before/T6-profile-seen-by-other-user.png)
![T6 after](evidence/after/T6-profile-seen-by-other-user.png)

Public profile without login, before and after:

![T6 public before](evidence/before/T6-public-profile-as-guest.png)
![T6 public after](evidence/after/T6-public-profile-as-guest.png)

API response without login, before and after:

![T6 API before](evidence/before/T6.png)
![T6 API after](evidence/after/T6.png)

## T7: limits on requests and size

Commit `e600350`. 2 tests.

**Problem.** The API contact form accepted unlimited messages of any length. A client could also request 100,000 items per page.

**Fix.** The API now uses the limits of the website form: three requests per hour and 2,000 characters. The page size stays between 1 and 100.

```php
// routes/api.php
Route::post('/contact', [ApiContactController::class, 'store'])
    ->middleware('throttle:3,60,api-contact'); // same limit as the web form

// Api/ContactController.php
'message' => ['required', 'string', 'max:2000'],

// Api/MangaController.php and Api/NewsController.php
->paginate(min(max($request->integer('per_page', 15), 1), 100));
```

**Result.** The 5,000-character message was refused (422). That request also counted towards the limit, so 2 of the 15 normal messages were accepted and 13 were blocked. `per_page=100000` returned a page size of 100.

![T7 before](evidence/before/T7.png)
![T7 after](evidence/after/T7.png)

**Remaining risk.** The newsletter form, the FAQ request form and comments do not have a rate limit yet. During the ZAP scan one account posted 1,200 comments.

While testing this, `GET /api/v1/mangas` returned a 500 error because `MangaResource` treated a text date as a date object. This is fixed too.

## T8: logging and monitoring

Commit `ede00ba`. 2 tests.

**Problem.** Forty failed logins left no line in any log file.

**Fix.** Security events go to a separate daily file, `storage/logs/security-<date>.log`, which is kept for 90 days.

| Event | When |
|---|---|
| `auth.login`, `auth.failed`, `auth.lockout` | Login on the website or API |
| `user.password_changed` | Any password change |
| `user.role_changed`, `user.admin_created`, `user.deleted` | Account and role changes |
| `admin.action` | Every admin request that changes data |
| `admin.denied` | A non-admin tries to open an admin page |

Each line has the time, the acting user's ID and the IP address. Passwords and tokens are never logged, and a test checks this for failed logins.

```php
// app/Services/SecurityLog.php
Log::channel('security')->info($event, $context + [
    'actor_id' => auth()->id(),
    'ip' => request()->ip(),
]);
```

**Result.** The same 40 attempts now give 40 log lines: 5 failed logins and 35 lockouts.

![T8 before](evidence/before/T8.png)
![T8 after](evidence/after/T8.png)

**Monitoring suggestion (not implemented).** Send the file to a central log system, so that someone with server access cannot erase it. Alert on more than 20 `auth.failed` or `auth.lockout` events from one IP address in five minutes, and on every `user.admin_created` or `user.role_changed` event. MangaVerse is a student project without a production log server, so this was not set up.

## T9: software composition analysis

Commit `0271f9f`. Checked by the audits below.

**Method.** `composer audit --locked` and `npm audit` compare the lock files with public vulnerability databases.

| Tool | Critical | High | Medium | Low | Before | After |
|---|---|---|---|---|---|---|
| `composer audit` | 1 | 29 | 85 | 23 | 138 advisories in 20 packages | 0 |
| `npm audit` | 3 | 8 | 4 | 1 | 16 packages | 0 |

The severity columns show the situation before the update.

**Fix.** `composer update` and `npm audit fix` updated the packages within the version ranges the project already allowed. Only the lock files changed.

| Package | Before | After |
|---|---|---|
| `laravel/framework` | 12.41.1 | 12.78.0 |
| `guzzlehttp/guzzle` | 7.10.0 | 7.19.1 |
| `vite` | 7.2.6 | 7.3.8 |
| `shell-quote` | 1.8.3 | 1.12.0 |
| `concurrently` | 9.2.1 | 9.2.5 |

![Composer before](evidence/before/composer-audit.png)
![Composer after](evidence/after/composer-audit.png)
![npm before](evidence/before/npm-audit.png)
![npm after](evidence/after/npm-audit.png)

**Prevention.** The GitHub Actions workflow `.github/workflows/dependency-audit.yml` runs both audits on every push and pull request, and every Monday. Its actions are pinned to a full commit SHA (commit `f3cfa6b`), because a version tag can be moved to other code.

**Remaining risk.** Zero advisories does not mean that the application is secure. An audit only finds published vulnerabilities, so new ones can appear at any time. The two tools also do not check PHP itself. ZAP did, and reported that the PHP version on the test laptop is outdated (see DAST).

## T14: email verification

Commits `a5e2cf6` and `1592235`. 5 tests.

**Problem.** The dashboard route asked for a verified email, but the `User` model did not support the check. Anyone could register with someone else's address and post comments.

**Fix.** `User` now implements `MustVerifyEmail`. Three related gaps were closed as well:

- API registration now sends the verification email.
- Changing the email through the API requires a new verification.
- Accounts created by an admin are marked as verified. The old code tried this, but Laravel ignored the field.

```php
class User extends Authenticatable implements MustVerifyEmail
```

The first version only protected the dashboard. Comments and favourites now need a verified email too, on the website and in the API:

```php
// routes/web.php
Route::middleware(['auth', 'verified'])->group(function () { /* comments and favourites */ });

// routes/api.php, inside the auth:sanctum group
Route::middleware('verified')->group(function () { /* comments and favourites */ });
```

**Result.** A new account that opens `/dashboard`, posts a comment or saves a favourite is sent to the verification page. The API answers 403. The test for comments and favourites fails on the old routes and passes on the new ones.

![T14 before](evidence/before/T14-dashboard-unverified-user.png)
![T14 after](evidence/after/T14-dashboard-unverified-user.png)

**Remaining risk.** An unverified user can still log in and edit their own account, on the website and in the API. This is on purpose, because they must be able to correct a wrong address.

## DAST

**Method.** OWASP ZAP 2.17.1 ran full scans from Docker against local copies. The scan without login ran on the original code, on this branch before T13, and on the final code (commit `71008b3`), each time with the same settings:

```bash
zap-full-scan.py -t http://host.docker.internal:8000 -m 2 -T 10 -z "-config scanner.maxScanDurationInMins=5"
```

| Scan without login | Before | Branch, before T13 | Final code |
|---|---|---|---|
| URLs found | 92 | 91 | 91 |
| Rules passed | 131 | 131 | 133 |
| Rules with a warning | 12 | 12 | 10 |

![ZAP before](evidence/before/zap-summary.png)
![ZAP on the final code, without login](evidence/final/zap-summary.png)

Two more scans ran on the final code with a login: one as a normal user and one as an administrator. `docs/security/zap-hook.py` sends the session cookie and API token of a test account and adds the API paths, because the spider only finds links. These scans had 15 minutes for active attacks and at most one minute per attack type.

| Scan with login (final code) | User | Administrator |
|---|---|---|
| URLs found | 181 | 258 |
| Attack types run | 29, of which 22 completed | 19, of which 6 completed |
| Attack requests | 12,994 | 4,631 |
| Rules passed | 133 | 134 |
| Rules with a warning | 10 | 9 |

![ZAP as user](evidence/final/zap-user-summary.png)
![ZAP as administrator](evidence/final/zap-admin-summary.png)

These numbers cannot be compared with the scans without login, because they cover other pages. The attack types are listed in `evidence/final/zap-user-rules.txt` and `zap-admin-rules.txt`. The full reports of these two scans are not in the repository, because they contain session cookies.

**Result.** On the final code ZAP no longer reports the missing Content-Security-Policy, the missing anti-clickjacking header, the missing `Cross-Origin-Opener-Policy`, the external JavaScript file or `X-Powered-By`. This confirms the T13 fix and the removal of the CDN script. The CSP warnings are new because there is now a policy to check.

ZAP did not find T4–T8 or T14 in the original code. These are mistakes in the rules of the application, such as who may see a birthday. A generic scanner does not know those rules, so they were tested separately with `reproduce.sh`.

| ZAP alert on the final code | Risk in ZAP | Assessment |
|---|---|---|
| SQL injection on `per_page` of `/api/v1/news` (user scan) | High | False positive. The code turns the value into a whole number. Five test values gave the same answer, byte for byte, and the same query with `limit 15` (`evidence/final/sqli-check.txt`). A likely cause is that ZAP posted 1,200 comments during the scan, and the answer contains the number of comments. |
| CSP allows `unsafe-inline` and `unsafe-eval` | Medium | Valid, accepted for now. The views use inline scripts and Alpine.js needs `unsafe-eval` (see T13). |
| Sub Resource Integrity missing | Medium | Accepted. Only the stylesheet of `fonts.bunny.net` is left. It contains no scripts, and the CSP allows no other external styles. |
| Application error disclosure, debug error message | Medium, Low | Only with `APP_DEBUG=true`, as on the test laptop. The spam check of the contact form then answers with a debug page of 930 KB. With `APP_DEBUG=false`, the default since T13, the same request returns a page of 1 KB without details. |
| Cross-domain misconfiguration | Medium | Accepted. The API allows other origins to read its answers, but it uses tokens and no cookies. Another website therefore cannot use the login of a visitor. |
| Cross-Origin Embedder and Resource Policy missing | Low | Open. T13 only added the Opener Policy. |
| `nosniff` and Permissions Policy missing | Low | Only on static files such as CSS and images. The web server sends these without passing through Laravel, so the header must be set there. |
| Cookie without `HttpOnly` | Low | Accepted. This is `XSRF-TOKEN`, which Laravel makes readable for JavaScript on purpose. The session cookie does have `HttpOnly`. |
| Big redirect, timestamp disclosure | Low | Accepted. ZAP bases these on the size of a redirect page and on numbers that look like a time. |

**PHP is still outdated.** The first scans reported PHP 8.4.16 as High, with 28 known vulnerabilities. The alert is gone because the application no longer shows its version, not because PHP was updated. This finding stays open until PHP is updated on every machine and server that runs MangaVerse.

**Limits of these scans.** ZAP stopped 7 attack types in the user scan and 13 in the administrator scan at the time limit, so the administrator scan is not complete. Other attack types did not run in that scan. The DOM XSS rule was switched off in the scans with login, because it crashed ZAP on the test laptop. The import from external manga APIs was excluded, so that no attack was sent to other services. The logout and the scan account of the administrator were excluded to keep the login active.

## Automated tests

`tests/Feature/Security` has 92 tests: 77 for Amine's threats and 15 in `SecurityTest.php` for T4–T8 and T14. Of these 15, 14 failed on the code without the fix. The other one checks that a normal profile change does not delete tokens.

The full suite has 127 tests and all of them pass. Three tests failed before the security work and were repaired in commit `71008b3`. The tests were wrong, not the application:

- `ExampleTest` opened the home page without creating the database tables.
- Two tests in `ProfileTest` used PATCH instead of PUT and did not send a username, which the profile form requires.

## Conclusion

Six of the seven threats in this part were High and T14 was Medium. After the fixes none is High: T4, T5 and T9 are Medium, and the others are Low. This does not mean that every finding is closed: PHP is still outdated, which ZAP rated High.

For T4–T8 and T14 the script or the tests show the behaviour before and after. For T9 both audits went from known vulnerabilities to none. ZAP confirmed the security headers, but it found none of the threats T4–T8 and T14. This shows why a scanner alone is not enough.

The most useful lesson is that the website was often protected while the API was not. Login limits, contact limits and message length existed on the website only. Putting rules in a shared place, such as the `User` model, prevents that difference.

The next steps are a PHP update, rate limits on comments and on the newsletter and FAQ forms, ending other sessions after a password change, a CSP without `unsafe-inline`, and alerts on the security log.
