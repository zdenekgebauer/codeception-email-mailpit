# Mailpit Module for the Codeception Testing Framework

This codeception module can be used to run tests against your [Mailpit](https://github.com/axllent/mailpit) instance.

Mailpit was inspired by MailHog, which is not developed anymore. Because it is not a 1:1 replacement, the API changed
and existing MailHog codeception modules cannot be used anymore.

This codeception module is based on [oqq/codeception-email-mailhog](https://github.com/oqq/codeception-email-mailhog)
(wich is a fork of [ericmartel/codeception-email-mailhog](https://github.com/ericmartel/codeception-email-mailhog)) and
brings nearly the same functionality for Mailpit as the mentioned modules did for MailHog.

This is a fork of [koehnlein/codeception-email-mailpit](https://github.com/koehnlein/codeception-email-mailpit) focused on
compatibility with [zdenekgebauer/codeception-email-mailhog](https://github.com/zdenekgebauer/codeception-email-mailhog).
Both packages contain the same class, so they cannot be installed together. See [CHANGELOG](CHANGELOG.md) for the differences.

## Requirements
- PHP 8.3 or newer
- Codeception 5.3 or newer
- a [PSR-18](https://www.php-fig.org/psr/psr-18/) HTTP client and [PSR-17](https://www.php-fig.org/psr/psr-17/) request factory,
  for example `guzzlehttp/guzzle` 7 or 8 (see [HTTP client](#http-client))

## Installation
Through composer, require the package:
```shell
composer req zdenekgebauer/codeception-email-mailpit --dev
```
Then turn it on in your Codeception suite yaml file
```yaml
class_name: FunctionalTester
modules:
    enabled:
        - Mailpit
    config:
        Mailpit:
            url: 'http://mailpit.dev'
            port: '8025'
```

## Configuration
`url` and `port` are required, everything else is optional:

| Key                         | Default | Description                                                   |
|-----------------------------|---------|---------------------------------------------------------------|
| `url`                       |         | Base URL of the Mailpit HTTP API                              |
| `port`                      |         | Port of the Mailpit HTTP API                                  |
| `timeout`                   | `1`     | Request timeout in seconds, Guzzle only (see below)           |
| `guzzleRequestOptions`      |         | Additional Guzzle client options, Guzzle only (see below)     |
| `deleteEmailsAfterScenario` | `false` | When true, all emails are deleted at the end of each scenario |

## HTTP client
The module talks to Mailpit through any PSR-18 HTTP client, so your project decides which HTTP
library is installed. The client is chosen in this order:

1. a client returned by your override of `createHttpClient()` (see below),
2. a Guzzle client built by the module, when `guzzlehttp/guzzle` is installed,
3. any other PSR-18 client found by [php-http/discovery](https://github.com/php-http/discovery).

`timeout` and `guzzleRequestOptions` have no PSR-18 counterpart, so they apply only in the second case.
Otherwise they are ignored and the module says so in the Codeception debug output (`--debug`), together
with the class of the client in use.

Most Codeception projects already have Guzzle, `codeception/module-phpbrowser` requires it. A project
without any HTTP client gets a test failure naming what is missing; install one, for example:
```bash
composer require --dev guzzlehttp/guzzle
# or
composer require --dev symfony/http-client nyholm/psr7
```

To supply a client of your own, for instance one configured differently than the suite config allows,
extend the module and override `createHttpClient()`:
```php
<?php
namespace Helper;

use Codeception\Module\Mailpit;
use Psr\Http\Client\ClientInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;

class MyMailpit extends Mailpit
{
    protected function createHttpClient(): ClientInterface
    {
        return new Psr18Client(HttpClient::create(['timeout' => 5]));
    }
}
```

## Added Methods
This Module adds a few public methods for the user, such as:
```php
deleteAllEmails()
```
Deletes all emails in Mailpit
```php
fetchEmails()
```
Fetches all email headers from Mialpit, sorts them by timestamp and assigns them to the current and unread inboxes
```php
accessInboxFor($address)
```
Filters emails to only keep those that are received by the provided address. A part of the address or name is enough, letter case matters
```php
openNextUnreadEmail()
```
Pops the most recent unread email and assigns it as the email to conduct tests on
```php
openNextAttachmentInOpenedEmail()
```
Pops the next attachment and assigns it as the attachment to conduct tests on

```php
seeInOpenedEmailBody($expected)
```
Checks the whole body, i.e. plain text and HTML. `seeInOpenedEmailTextBody()` and `seeInOpenedEmailHtmlBody()` check only one of them
```php
grabRealTextBodyFromEmail()
```
Returns the plain text the email was sent with, or `null` if it has none. Same as `grabBodyFromEmail('text/plain')`

If an email has HTML but no plain text, Mailpit generates the text from HTML. `grabTextBodyFromEmail()` and
`...EmailTextBody()` work with the generated text too, so they do not reveal a missing plain text version.
`grabRealTextBodyFromEmail()`, `grabBodyFromEmail()` and `...EmailBody()` ignore it.

## Example Test
Here is a simple scenario where we test the content of an email.  For a detailed list of all available test methods, please refer to the [Codeception Email Testing Framework][CodeceptionEmailTestingFramework].
```php
<?php
$I = new FunctionalTester($scenario);
$I->am('a member');
$I->wantTo('request a reset password link');

// First, remove all existing emails in the Mailpit inbox
$I->deleteAllEmails();

// Implementation is up to the user, use this as an example
$I->requestAPasswordResetLink();

// Query Mailpit and fetch all available emails
$I->fetchEmails();

// This is optional, but will filter the emails in case you're sending multiple emails or use the BCC field
$I->accessInboxFor('testuser@example.com');

// A new email should be available and it should be unread
$I->haveEmails();
$I->haveUnreadEmails();

// Set the next unread email as the email to perform operations on
$I->openNextUnreadEmail();

// After opening the only available email, the unread inbox should be empty
$I->dontHaveUnreadEmails();

// Validate the content of the opened email, all of these operations are performed on the same email
$I->seeInOpenedEmailSubject('Your Password Reset Link');
$I->seeInOpenedEmailTextBody('Follow this link to reset your password');
$I->seeInOpenedEmailHtmlBody('<a href="https://www.example.org/">Follow this link to reset your password</a>');
$I->seeInOpenedEmailRecipients('testuser@example.com');

// Validate if email has attachments
$I->haveAttachmentsInOpenedEmail();

// Open next attachment
$I->openNextAttachmentInOpenedEmail();

// Validate metadata of the attachment
$I->seeInFilenameOfOpenedAttachment();
$I->grabFilenameFromOpenedAttachment();
$I->grabContentTypeFromOpenedAttachment();
$I->grabSizeFromOpenedAttachment();

// Validate decoded content of the attachment (Mailpit converts text to UTF-8)
$I->seeInContentOfOpenedAttachment('expected text');
$I->grabContentFromOpenedAttachment();
```

## Migrate from MailHog Codeception Module
In case you want to switch from `codeception-email-mailhog` to this module, you need to follow these small steps:  

### Remove old MailHog module
Depending on which fork of `codeception-email-mailhog` you have installed, you can uninstall it with
```shell
composer remove zdenekgebauer/codeception-email-mailhog --dev
```
or
```shell
composer remove oqq/codeception-email-mailhog --dev
```
or maybe any other package name of the fork, you use.

### Add new Mailpit module instead
```shell
composer req zdenekgebauer/codeception-email-mailpit --dev
```
   
### Update Codeception configuration:
Change module name in Codeception configuration file(s) from `MailHog` to `Mailpit` and rebuild the actors with `codecept build`.
The configuration keys are the same.

### Refactor your Cests:

* `$I->...EmailBody(...)` and `$I->grabBodyFromEmail()` work with the decoded plain text and HTML of the email, not with its MIME source. Checks for attachments, part headers or encoded content in the body have to be rewritten, e.g. to `$I->seeInFilenameOfOpenedAttachment(...)`
* Checks of attachment content encoded in the body can be replaced with `$I->seeInContentOfOpenedAttachment(...)`
* `$I->grabHeadersFromEmail()` returns header names as normalized by Mailpit, e.g. `Message-Id` instead of `Message-ID`
* Emails are sorted by the time Mailpit received them, not by the `Date` header
* `$I->accessInboxForCc()` and `$I->accessInboxForBcc()` match a part of the address too, same as `$I->accessInboxForTo()`
* The opened email is closed after each test, a test cannot continue with the email opened by the previous one
* The name in `$I->canSeeInOpenedEmailSender` is now encapsulated in double quotes. So if you used `$I->canSeeInOpenedEmailSender('My Name <me@example.org>')` before replace it with `$I->canSeeInOpenedEmailSender('"My Name" <me@example.org>');`
