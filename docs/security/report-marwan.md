# Marwan's part: T4–T9 and T14

This part covers the risk method, threats T4–T9 and T14, SCA, DAST, logging and the conclusion. Threat numbers follow Amine's STRIDE table. "Before" is commit `a565327`. All tests ran on a local copy at `127.0.0.1` with test accounts.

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
| T14 | Spoofing | Email verification not enforced | Medium | Low | Low | Low |

T4, T5 and T9 stay Medium because their impact is still High. The fixes only lower the likelihood.

## T4: rate limiting on API login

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

**Result.** The old token returned 401 after the password change. Before, it returned 200.

![T5 before](evidence/before/T5.png)
![T5 after](evidence/after/T5.png)

**Remaining risk.** Website sessions on other devices stay active after a password change.

## T6: private profile data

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

**Remaining risk.** The newsletter and FAQ request forms do not have a rate limit yet.

While testing this, `GET /api/v1/mangas` returned a 500 error because `MangaResource` treated a text date as a date object. This is fixed too.

## T8: logging and monitoring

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

**Prevention.** The GitHub Actions workflow `.github/workflows/dependency-audit.yml` runs both audits on every push and pull request, and every Monday.

**Remaining risk.** An audit only finds published vulnerabilities, so new ones can appear at any time. The two tools also do not check PHP itself. ZAP did, and found that the PHP version on the test laptop is outdated (see DAST).

## T14: email verification

**Problem.** The dashboard route asked for a verified email, but the `User` model did not support the check. Anyone could register with someone else's address.

**Fix.** `User` now implements `MustVerifyEmail`. Three related gaps were closed as well:

- API registration now sends the verification email.
- Changing the email through the API requires a new verification.
- Accounts created by an admin are marked as verified. The old code tried this, but Laravel ignored the field.

```php
class User extends Authenticatable implements MustVerifyEmail
```

**Result.** A new account that opens `/dashboard` is sent to the verification page.

![T14 before](evidence/before/T14-dashboard-unverified-user.png)
![T14 after](evidence/after/T14-dashboard-unverified-user.png)

**Remaining risk.** Only the dashboard requires a verified email. Comments, favourites and the API do not. The risk was already Low, so this was accepted.

## DAST

**Method.** OWASP ZAP 2.17.1 ran a full scan from Docker against two local copies: the original code with its old packages, and the fixed code with the updated packages. Both scans used the same settings: two minutes to find pages and at most five minutes of active attacks.

```bash
zap-full-scan.py -t http://host.docker.internal:8000 -m 2 -T 10 -z "-config scanner.maxScanDurationInMins=5"
```

| | Before | After |
|---|---|---|
| URLs found | 92 | 91 |
| Rules passed | 131 | 131 |
| Rules with a warning | 12 | 12 |

![ZAP before](evidence/before/zap-summary.png)
![ZAP after](evidence/after/zap-summary.png)

The full reports are in `evidence/before/zap.html` and `evidence/after/zap.html`.

**Result.** ZAP reported the same alerts before and after. This has two meanings:

- The fixes and package updates did not add a problem that ZAP can detect.
- ZAP did not find T4–T8 or T14. These are mistakes in the rules of the application, such as who may see a birthday. A generic scanner does not know those rules, so they were tested separately with `reproduce.sh`.

ZAP reported no SQL injection or cross-site scripting.

| ZAP alert | Risk in ZAP | Assessment |
|---|---|---|
| PHP version with known vulnerabilities | High | Valid. PHP 8.4.16 on the test laptop has 28 known vulnerabilities according to ZAP, 2 of them critical. Update PHP, and check the version on any public server. |
| CSP and anti-clickjacking headers missing | Medium | Valid. This confirms T13. |
| Sub Resource Integrity missing, cross-domain JavaScript | Medium, Low | Valid. `layouts/public.blade.php` loads Alpine.js from a CDN as version `3.x.x`, so the code can change without notice. Use a fixed version with an `integrity` hash, or bundle it with Vite. |
| `nosniff`, Permissions Policy and Cross-Origin headers missing | Low | Valid. Add them together with the headers of T13. |
| `X-Powered-By` shows the PHP version | Low | Valid. Set `expose_php = Off` in `php.ini`. |
| Cookie without `HttpOnly` | Low | Accepted. This is `XSRF-TOKEN`, which Laravel makes readable for JavaScript on purpose. The session cookie does have `HttpOnly`. |
| Big redirect, timestamp disclosure | Low | Accepted. ZAP bases these on the size of a redirect page and on numbers that look like a time. No sensitive data was found in them. |

**Limits of this scan.** ZAP was not logged in, so it did not test the admin panel or the pages behind the login. The scan started from the website and did not import the API routes. Because of the time limit, some attack rules may not have run completely. A longer scan with a test account is a useful next step.

## Automated tests

`tests/Feature/SecurityTest.php` has 14 tests for T4–T8 and T14. On the original code 13 of them failed. The other one checks that a normal profile change does not delete tokens. All 14 pass after the fixes, also with the updated packages.

The full suite has 36 passing and 3 failing tests. Those 3 also failed before the fixes:

- `ExampleTest` opens the home page without creating the database tables.
- Two tests in `ProfileTest` do not send a username, which the profile form requires.

## Conclusion

Six of the seven threats in this part were High. After the fixes none is High: T4, T5 and T9 are Medium, and the others are Low. For T4–T8 and T14 the same script shows the behaviour before and after. For T9 both audits went from known vulnerabilities to none. ZAP gave the same alerts before and after, which shows why a scanner alone is not enough.

The most useful lesson is that the website was often protected while the API was not. Login limits, contact limits and message length existed on the website only. Putting rules in a shared place, such as the `User` model, prevents that difference.

The next steps are a PHP update, a fixed Alpine.js version, a ZAP scan with a login, rate limits on the newsletter and FAQ forms, ending other sessions after a password change, and alerts on the security log.
