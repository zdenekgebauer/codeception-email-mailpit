# Changelog

## 1.0.0 (2026-12-24)

First release of the fork. Changes are listed against `koehnlein/codeception-email-mailpit` 0.3.4.

### Added

- Methods known from `zdenekgebauer/codeception-email-mailhog`: `seeInOpenedEmailBody()`, `dontSeeInOpenedEmailBody()`,
  `seeInEmailBody()`, `dontSeeInEmailBody()`, `grabBodyFromEmail()`, `grabHeadersFromEmail()`, `seeInOpenedEmailPriority()`,
  `dontSeeInOpenedEmailPriority()`, `seeInEmailPriority()` and `dontSeeInEmailPriority()`.
- `grabRealTextBodyFromEmail()` returns the plain text the email was sent with. Mailpit generates the text from HTML when
  the email has none, `grabRealTextBodyFromEmail()`, `grabBodyFromEmail()` and `...EmailBody()` ignore the generated text.
- `grabContentFromOpenedAttachment()` and `seeInContentOfOpenedAttachment()`.
- Support for Guzzle 8 and for any PSR-18 HTTP client, `protected createHttpClient()` to supply your own.

### Fixed

- `fetchEmails()` fetches all emails, not only the last 50, and sorts them including fractions of a second.
- `grabHeaderFromOpenedEmail()` returns an empty array for a missing header instead of a `TypeError`.
- `getEmailPriority()` no longer fails with a `TypeError`.
- Assertions used before the first `openNextUnreadEmail()` or `openNextAttachmentInOpenedEmail()` open the next email or
  attachment instead of failing with "must not be accessed before initialization".
- Opening another email closes the attachment of the previous one.
- Opening an attachment no longer lowers the number of attachments of the email.

### BREAKING

- Package renamed to `zdenekgebauer/codeception-email-mailpit`. The class `Codeception\Module\Mailpit` is unchanged.
- Dropped support for PHP 8.1 and 8.2, Codeception older than 5.3 and Guzzle 6.
- `guzzlehttp/guzzle` is no longer a dependency, the project has to provide a PSR-18 client.
- `accessInboxFor()`, `accessInboxForTo()`, `accessInboxForCc()` and `accessInboxForBcc()` match a part of the address or
  name, exact match is no longer required.
- The opened email and attachment are closed after each test.
- For subclasses: `$mailpit` is typed `Psr\Http\Client\ClientInterface`, requests use absolute URLs instead of the Guzzle
  option `base_uri`, and `sortEmails()` changed from `($inbox): void` to `(array $inbox): array`.
