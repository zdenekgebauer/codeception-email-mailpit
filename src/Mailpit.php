<?php

namespace Codeception\Module;

use Codeception\Module;
use Codeception\TestInterface;
use DateTimeImmutable;
use GuzzleHttp\Client as GuzzleClient;
use Http\Discovery\Exception as DiscoveryException;
use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Throwable;

class Mailpit extends Module
{
    use TestsEmails;

    /**
     * Codeception exposed variables.
     */
    protected array $config = [
        'url',
        'port',
        'guzzleRequestOptions',
        'deleteEmailsAfterScenario',
        'timeout',
    ];

    /**
     * Codeception required variables.
     */
    protected array $requiredFields = ['url', 'port'];

    /**
     * HTTP Client to interact with Mailpit.
     */
    protected ClientInterface $mailpit;

    /**
     * Raw email header data converted to JSON.
     */
    protected array $fetchedEmails;

    /**
     * Currently selected set of email headers to work with.
     */
    protected array $currentInbox;

    /**
     * Starts as the same data as the current inbox, but items are removed as they're used.
     */
    protected array $unreadInbox;

    /**
     * Contains the currently open email on which test operations are conducted.
     */
    protected mixed $openedEmail = null;

    /**
     * Contains the currently open attachment on the currently opened email.
     */
    protected mixed $openedAttachment = null;

    private string $baseUrl;

    // the Guzzle-specific config keys apply only to a client built by createGuzzleClient()
    private bool $guzzleClientBuiltByModule = false;

    private RequestFactoryInterface $requestFactory;

    public function _initialize(): void
    {
        $this->baseUrl = trim($this->config['url'], '/') . ':' . $this->config['port'];

        try {
            $this->requestFactory = Psr17FactoryDiscovery::findRequestFactory();
            $this->mailpit = $this->createHttpClient();
        } catch (DiscoveryException $e) {
            $this->fail($e->getMessage());
        }

        $this->debugSection('Mailpit', 'HTTP client: ' . get_class($this->mailpit));
        if (!$this->guzzleClientBuiltByModule && $this->hasGuzzleSpecificConfig()) {
            $this->debugSection(
                'Mailpit',
                'timeout and guzzleRequestOptions have no effect, the HTTP client was not built by the module from Guzzle'
            );
        }
    }

    /**
     * Method executed after each scenario.
     */
    public function _after(TestInterface $test): void
    {
        $this->openedEmail = null;
        $this->openedAttachment = null;

        if (isset($this->config['deleteEmailsAfterScenario']) && $this->config['deleteEmailsAfterScenario']) {
            $this->deleteAllEmails();
        }
    }

    /**
     * Fetch Emails.
     *
     * Accessible from tests, fetches all emails
     */
    public function fetchEmails(): void
    {
        $this->fetchedEmails = [];

        // Mailpit returns only 50 emails by default
        $response = $this->sendApiRequest('GET', '/api/v1/messages?limit=1000000');
        $this->fetchedEmails = json_decode($response, false)->messages;
        $this->fetchedEmails = $this->sortEmails($this->fetchedEmails);

        // by default, work on all emails
        $this->setCurrentInbox($this->fetchedEmails);
    }

    /**
     * Access Inbox For *.
     *
     * Filters emails to only keep those that are received by the provided address
     *
     * @param string $address Recipient address' inbox
     */
    public function accessInboxFor(string $address): void
    {
        $inbox = [];

        foreach ($this->fetchedEmails as $email) {
            if (
                $this->findInNamesAndAddresses($email->To ?? [], $address)
                || $this->findInNamesAndAddresses($email->Cc ?? [], $address)
                || $this->findInNamesAndAddresses($email->Bcc ?? [], $address)
            ) {
                $inbox[] = $email;
            }
        }
        $this->setCurrentInbox($inbox);
    }

    /**
     * Access Inbox For To.
     *
     * Filters emails to only keep those that are received by the provided address
     *
     * @param string $address Recipient address' inbox
     */
    public function accessInboxForTo(string $address): void
    {
        $inbox = [];

        foreach ($this->fetchedEmails as $email) {
            if ($this->findInNamesAndAddresses($email->To ?? [], $address)) {
                $inbox[] = $email;
            }
        }
        $this->setCurrentInbox($inbox);
    }

    /**
     * Access Inbox For CC.
     *
     * Filters emails to only keep those that are received by the provided address
     *
     * @param string $address Recipient address' inbox
     */
    public function accessInboxForCc(string $address): void
    {
        $inbox = [];

        foreach ($this->fetchedEmails as $email) {
            if ($this->findInNamesAndAddresses($email->Cc ?? [], $address)) {
                $inbox[] = $email;
            }
        }
        $this->setCurrentInbox($inbox);
    }

    /**
     * Access Inbox For BCC.
     *
     * Filters emails to only keep those that are received by the provided address
     *
     * @param string $address Recipient address' inbox
     */
    public function accessInboxForBcc($address): void
    {
        $inbox = [];

        foreach ($this->fetchedEmails as $email) {
            if ($this->findInNamesAndAddresses($email->Bcc ?? [], $address)) {
                $inbox[] = $email;
            }
        }
        $this->setCurrentInbox($inbox);
    }

    /**
     * Delete All Emails.
     *
     * Accessible from tests, deletes all emails
     */
    public function deleteAllEmails(): void
    {
        $this->sendApiRequest('DELETE', '/api/v1/messages');
    }

    /**
     * Open Next Unread Email.
     *
     * Pops the most recent unread email and assigns it as the email to conduct tests on
     */
    public function openNextUnreadEmail(): void
    {
        $this->openedEmail = $this->getMostRecentUnreadEmail();
        $this->openedAttachment = null;
    }

    /**
     * Open next attachment in opened email.
     *
     * Pops the next attachment and assigns it as the attachment to conduct tests on
     */
    public function openNextAttachmentInOpenedEmail(): void
    {
        $this->openedAttachment = $this->getNextAttachmentInOpenedEmail();
    }

    /**
     * Load headers, if not done yet and return the requested header
     *
     * @return null|array<string>
     */
    protected function getHeader(\stdClass $email, string $header): ?array
    {
        return $this->getHeaders($email)->{$header} ?? null;
    }

    /**
     * Load headers, if not done yet and return all of them
     */
    protected function getHeaders(\stdClass $email): \stdClass
    {
        if (!isset($email->headers)) {
            $email->headers = json_decode($this->sendApiRequest('GET', "/api/v1/message/{$email->ID}/headers"), false);
        }

        return $email->headers;
    }

    /**
     * Find Address/Name item which contains the current search string
     *
     * @param array<\stdClass> $haystack
     */
    protected function findInNamesAndAddresses(array $haystack, string $needle): ?\stdClass
    {
        foreach ($haystack as $row) {
            if (
                str_contains(sprintf('%s <%s>', $row->Name, $row->Address), $needle)
                || str_contains($this->namesAndAddressesToString([$row]), $needle)
            ) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param array<\stdClass> $namesAndAddresses
     */
    protected function namesAndAddressesToString(array $namesAndAddresses): string
    {
        return implode(', ', array_map(
            function ($nameAndAddress) {
                return sprintf('"%s" <%s>', $nameAndAddress->Name, $nameAndAddress->Address);
            },
            $namesAndAddresses
        ));
    }

    /**
     * Get Opened Email.
     *
     * Main method called by the tests, providing either the currently open email or the next unread one
     *
     * @param bool $fetchNextUnread Goes to the next Unread Email
     *
     * @return mixed Returns a JSON encoded Email
     */
    protected function getOpenedEmail($fetchNextUnread = false)
    {
        if ($fetchNextUnread || $this->openedEmail === null) {
            $this->openNextUnreadEmail();
        }

        return $this->openedEmail;
    }

    protected function getOpenedAttachment(bool $fetchNextAttachment = false): mixed
    {
        if ($fetchNextAttachment || $this->openedAttachment === null) {
            $this->openNextAttachmentInOpenedEmail();
        }

        return $this->openedAttachment;
    }

    /**
     * Get Most Recent Unread Email.
     *
     * Pops the most recent unread email, fails if the inbox is empty
     *
     * @return mixed Returns a JSON encoded Email
     */
    protected function getMostRecentUnreadEmail()
    {
        if (count($this->unreadInbox) === 0) {
            $this->fail('Unread Inbox is Empty');
        }

        $email = array_shift($this->unreadInbox);

        return $this->getFullEmail($email->ID);
    }

    /**
     * Get Full Email.
     *
     * Returns the full content of an email
     *
     * @param string $id ID from the header
     *
     * @return mixed Returns a JSON encoded Email
     */
    protected function getFullEmail($id)
    {
        return json_decode($this->sendApiRequest('GET', "/api/v1/message/{$id}"), false);
    }

    /**
     * Create HTTP Client.
     *
     * Returns the client used for every request to Mailpit, a Guzzle client built from
     * the module config when Guzzle is installed, otherwise a discovered PSR-18 client.
     * Override it to supply a client of your own.
     *
     * @return ClientInterface HTTP client
     */
    protected function createHttpClient(): ClientInterface
    {
        if (class_exists(GuzzleClient::class)) {
            return $this->createGuzzleClient();
        }

        return Psr18ClientDiscovery::find();
    }

    /**
     * Get Email Subject.
     *
     * Returns the subject of an email
     *
     * @param mixed $email Email
     *
     * @return string Subject
     */
    protected function getEmailSubject($email): string
    {
        return $email->Subject;
    }

    /**
     * Get Email Body.
     *
     * Returns the body of an email
     *
     * @param mixed $email Email
     *
     * @return string Body
     */
    protected function getEmailTextBody($email): string
    {
        return $email->Text;
    }

    /**
     * Get Email HTML Body.
     *
     * Returns the body of an email
     *
     * @param mixed $email Email
     *
     * @return string Body
     */
    protected function getEmailHtmlBody($email): string
    {
        return $email->HTML;
    }

    /**
     * Get Email Body.
     *
     * Returns the decoded plain text and HTML body of an email, without a text generated by Mailpit
     *
     * @param mixed $email Email
     *
     * @return string Body
     */
    protected function getEmailBody($email): string
    {
        $text = $this->getEmailRealTextBody($email);
        $html = $this->getEmailHtmlBody($email);

        return $text === null || $html === '' ? $text . $html : $text . "\r\n" . $html;
    }

    /**
     * Get Email Real Text Body.
     *
     * Returns the plain text body the email was sent with
     *
     * @param mixed $email Email
     *
     * @return null|string Body, null if the email has no plain text part
     */
    protected function getEmailRealTextBody($email): ?string
    {
        $text = $this->getEmailTextBody($email);
        if ($text === '' || $this->getEmailHtmlBody($email) === '') {
            return $text === '' ? null : $text;
        }

        // Mailpit fills Text from HTML when the text part is missing or empty, only the source tells them apart
        if (!isset($email->hasTextPart)) {
            $email->hasTextPart = $this->hasTextPart($this->sendApiRequest('GET', "/api/v1/message/{$email->ID}/raw"));
        }

        return $email->hasTextPart ? $text : null;
    }

    /**
     * Check if the MIME entity contains a plain text part which is neither empty nor an attachment
     */
    protected function hasTextPart(string $entity): bool
    {
        [$headers, $body] = preg_split('/^\r?\n|\r?\n\r?\n/', $entity, 2) + [1 => ''];
        $headers = preg_replace('/\r?\n[ \t]+/', ' ', $headers);
        $contentType = preg_match('/^Content-Type:\s*(.+)$/mi', $headers, $match) ? trim($match[1]) : '';

        if (preg_match('~^multipart/.*;\s*boundary\s*=\s*(?|"([^"]+)"|([^\s;]+))~i', $contentType, $match)) {
            $delimiter = '--' . preg_quote($match[1], '/');
            $body = preg_split('/^' . $delimiter . '--[ \t]*\r?$/m', $body, 2)[0];
            foreach (array_slice(preg_split('/^' . $delimiter . '[ \t]*\r?\n/m', $body), 1) as $part) {
                if ($this->hasTextPart($part)) {
                    return true;
                }
            }

            return false;
        }

        return preg_match('~^text/plain\b~i', $contentType) === 1
            && preg_match('/^Content-Disposition:\s*attachment\b/mi', $headers) === 0
            && trim($body) !== '';
    }

    /**
     * Get Email To.
     *
     * Returns the string containing the persons included in the To field
     *
     * @param mixed $email Email
     *
     * @return string To
     */
    protected function getEmailTo($email): string
    {
        return $this->namesAndAddressesToString($email->To ?? []);
    }

    /**
     * Get Email CC.
     *
     * Returns the string containing the persons included in the CC field
     *
     * @param mixed $email Email
     *
     * @return string CC
     */
    protected function getEmailCC($email): string
    {
        return $this->namesAndAddressesToString($email->Cc ?? []);
    }

    /**
     * Get Email BCC.
     *
     * Returns the string containing the persons included in the BCC field
     *
     * @param mixed $email Email
     *
     * @return string BCC
     */
    protected function getEmailBCC($email): string
    {
        return $this->namesAndAddressesToString($email->Bcc ?? []);
    }

    /**
     * Get Email Recipients.
     *
     * Returns the string containing all of the recipients, such as To, CC and if provided BCC
     *
     * @param mixed $email Email
     *
     * @return string Recipients
     */
    protected function getEmailRecipients($email): string
    {
        return implode(' ', [
            $this->namesAndAddressesToString($email->To ?? []),
            $this->namesAndAddressesToString($email->Cc ?? []),
            $this->namesAndAddressesToString($email->Bcc ?? []),
        ]);
    }

    /**
     * Get Email Sender.
     *
     * Returns the string containing the sender of the email
     *
     * @param mixed $email Email
     *
     * @return string Sender
     */
    protected function getEmailSender($email): string
    {
        return $this->namesAndAddressesToString([$email->From]);
    }

    /**
     * Get Email Reply To.
     *
     * Returns the string containing the address to reply to
     *
     * @param mixed $email Email
     *
     * @return string ReplyTo
     */
    protected function getEmailReplyTo($email): string
    {
        return $this->namesAndAddressesToString($email->ReplyTo ?? []);
    }

    /**
     * Get Email Priority.
     *
     * Returns the priority of the email, empty string if the header is missing
     *
     * @param mixed $email Email
     *
     * @return string Priority
     */
    protected function getEmailPriority($email): string
    {
        return $this->getHeader($email, 'X-Priority')[0] ?? '';
    }

    /**
     * Set Current Inbox.
     *
     * Sets the current inbox to work on, also create a copy of it to handle unread emails
     *
     * @param array $inbox Inbox
     */
    protected function setCurrentInbox($inbox): void
    {
        $this->currentInbox = $inbox;
        $this->unreadInbox = $inbox;
    }

    /**
     * Get Current Inbox.
     *
     * Returns the complete current inbox
     *
     * @return array Current Inbox
     */
    protected function getCurrentInbox(): array
    {
        return $this->currentInbox;
    }

    /**
     * Get Unread Inbox.
     *
     * Returns the inbox containing unread emails
     *
     * @return array Unread Inbox
     */
    protected function getUnreadInbox(): array
    {
        return $this->unreadInbox;
    }

    protected function getNextAttachmentInOpenedEmail(): mixed
    {
        if ($this->openedEmail === null) {
            $this->fail('No email is opened');
        }
        if ($this->openedEmail->Attachments === []) {
            $this->fail('No attachments in opened email');
        }

        $attachments = $this->openedEmail->Attachments;
        $openedPosition = array_search($this->openedAttachment ?? null, $attachments, true);
        $nextPosition = $openedPosition === false ? 0 : $openedPosition + 1;
        if (!isset($attachments[$nextPosition])) {
            $this->fail('No more attachments in opened email');
        }

        return $attachments[$nextPosition];
    }

    /**
     * Load decoded content of the attachment
     */
    protected function getAttachmentContent(\stdClass $email, \stdClass $attachment): string
    {
        return $this->sendApiRequest('GET', "/api/v1/message/{$email->ID}/part/{$attachment->PartID}");
    }

    /**
     * Sort Emails.
     *
     * Sorts the inbox based on the timestamp, newest first
     *
     * @param array $inbox Inbox to sort
     *
     * @return array Sorted inbox
     */
    protected function sortEmails(array $inbox): array
    {
        usort($inbox, [$this, 'sortEmailsByCreationDatePredicate']);

        return $inbox;
    }

    /**
     * Sort Emails By Creation Date Predicate.
     *
     * Compares the creation time of two emails including fractions of a second
     *
     * @param mixed $emailA Email
     * @param mixed $emailB Email
     *
     * @return int Which email should go first
     */
    protected static function sortEmailsByCreationDatePredicate($emailA, $emailB): int
    {
        return new DateTimeImmutable($emailB->Created) <=> new DateTimeImmutable($emailA->Created);
    }

    /**
     * @return GuzzleClient Client configured by timeout and guzzleRequestOptions
     */
    private function createGuzzleClient(): GuzzleClient
    {
        // Guzzle 8 validates the option type, so a string from the suite config must be cast
        $config = ['timeout' => (float)($this->config['timeout'] ?? 1)];
        if (isset($this->config['guzzleRequestOptions']) && is_array($this->config['guzzleRequestOptions'])) {
            foreach ($this->config['guzzleRequestOptions'] as $option => $value) {
                $config[$option] = $value;
            }
        }
        $this->guzzleClientBuiltByModule = true;

        return new GuzzleClient($config);
    }

    /**
     * @return bool True when timeout or guzzleRequestOptions is configured
     */
    private function hasGuzzleSpecificConfig(): bool
    {
        return isset($this->config['timeout']) || isset($this->config['guzzleRequestOptions']);
    }

    /**
     * Sends a request to the Mailpit API, any transport error or error status fails the test.
     *
     * @param string $method HTTP method
     * @param string $path API path starting with a slash
     *
     * @return string Response body
     */
    private function sendApiRequest(string $method, string $path): string
    {
        try {
            $request = $this->requestFactory->createRequest($method, $this->baseUrl . $path);
            $response = $this->mailpit->sendRequest($request);
        } catch (Throwable $e) {
            $this->fail('Exception: ' . $e->getMessage());
        }

        // unlike Guzzle's request(), PSR-18 sendRequest() does not throw on an error status
        if ($response->getStatusCode() >= 400) {
            $this->fail(sprintf(
                'Exception: %s %s resulted in a %d %s response',
                $method,
                $request->getUri(),
                $response->getStatusCode(),
                $response->getReasonPhrase()
            ));
        }

        return (string)$response->getBody();
    }
}
