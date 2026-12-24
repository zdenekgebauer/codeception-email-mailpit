<?php

namespace Codeception\Module\Tests;

use Codeception\Exception\ModuleConfigException;
use Codeception\Lib\ModuleContainer;
use Codeception\Module\Mailpit;
use Codeception\TestInterface;
use Error;
use GuzzleHttp\Client as GuzzleClient;
use Http\Discovery\ClassDiscovery;
use Http\Discovery\Psr17FactoryDiscovery;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;

class MailpitTest extends TestCase
{
    private const URL = 'http://test';
    private const PORT = 8888;

    private static $allMessagesJson = <<<JSON
{
    "total": 1,
    "unread": 1,
    "count": 1,
    "messages_count": 1,
    "start": 0,
    "tags": [],
    "messages": [
        {
            "ID": "fc5666d2-b7f2-4c53-a213-75029127887a",
            "MessageID": "fd791a87dace8d118813757450302242@test.com",
            "Read": false,
            "From": {
                "Name": "Jane Smith",
                "Address": "from@test.com"
            },
            "To": [
                {
                    "Name": "John Doe",
                    "Address": "to@test.com"
                }
            ],
            "Cc": [
                {
                    "Name": "Carbon Copy",
                    "Address": "carbon@copy.ru"
                }
            ],
            "Bcc": [
                {
                    "Name": "",
                    "Address": "blind-carbon@copy.ru"
                }
            ],
            "Subject": "An email",
            "Created": "2023-09-16T19:18:33.164Z",
            "Tags": [],
            "Size": 1886,
            "Attachments": 0
        }
    ]
}
JSON;

    private static $singleMessageJson = <<<JSON
{
    "ID": "fc5666d2-b7f2-4c53-a213-75029127887a",
    "MessageID": "fd791a87dace8d118813757450302242@test.com",
    "Read": true,
    "From": {
        "Name": "Jane Smith",
        "Address": "from@test.com"
    },
    "To": [
        {
            "Name": "John Doe",
            "Address": "to@test.com"
        }
    ],
    "Cc": [
        {
            "Name": "Carbon Copy",
            "Address": "carbon@copy.ru"
        }
    ],
    "Bcc": [
        {
            "Name": "",
            "Address": "blind-carbon@copy.ru"
        }
    ],
    "ReplyTo": [
        {
            "Name": "Reply To",
            "Address": "reply-to@test.com"
        }
    ],
    "ReturnPath": "from@test.com",
    "Subject": "An email",
    "Date": "2023-09-16T19:18:33Z",
    "Tags": [],
    "Text": "Plain Text",
    "HTML": "\u003cbody\u003eHTML Text\u003c/body\u003e",
    "Size": 1886,
    "Inline": [],
    "Attachments": [
        {
            "PartID": "2",
            "FileName": "dummy.png",
            "ContentType": "image/png",
            "ContentID": "",
            "Size": 1575
        }
    ]
}
JSON;

    private static $singleMessageWithoutAttachmentsJson = <<<JSON
{
    "ID": "fc5666d2-b7f2-4c53-a213-75029127887a",
    "MessageID": "fd791a87dace8d118813757450302242@test.com",
    "Read": true,
    "From": {
        "Name": "Jane Smith",
        "Address": "from@test.com"
    },
    "To": [
        {
            "Name": "John Doe",
            "Address": "to@test.com"
        }
    ],
    "Cc": [
        {
            "Name": "Carbon Copy",
            "Address": "carbon@copy.ru"
        }
    ],
    "Bcc": [
        {
            "Name": "",
            "Address": "blind-carbon@copy.ru"
        }
    ],
    "ReplyTo": [
        {
            "Name": "Reply To",
            "Address": "reply-to@test.com"
        }
    ],
    "ReturnPath": "from@test.com",
    "Subject": "An email",
    "Date": "2023-09-16T19:18:33Z",
    "Tags": [],
    "Text": "Plain Text",
    "HTML": "\u003cbody\u003eHTML Text\u003c/body\u003e",
    "Size": 1886,
    "Inline": [],
    "Attachments": []
}
JSON;

    private static $singleAttachmentJson = <<<JSON
{
    "PartID": "2",
    "FileName": "dummy.png",
    "ContentType": "image/png",
    "ContentID": "",
    "Size": 1575
}
JSON;

    private static $singleHeaderJson = <<<JSON
{
    "X-Priority": [
        "high"
    ]
}
JSON;


    private Mailpit $mailpit;

    public function testFetchEmailsPositive(): void
    {
        $client = $this->buildClient();
        $this->mailpit->setClient($client);
        $this->mailpit->fetchEmails();

        $this->assertEquals(json_decode(self::$allMessagesJson, false)->messages, $this->mailpit->getCurrentInbox());
        $this->assertEquals(json_decode(self::$allMessagesJson, false)->messages, $this->mailpit->getUnreadInbox());
    }

    public function testFetchEmailsNegative(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::atLeastOnce())
            ->method('sendRequest')
            ->with(self::isRequest('GET', '/api/v1/messages?limit=1000000'))
            ->willThrowException(new \Exception('Test exception'));

        $this->mailpit->setClient($client);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Exception: Test exception');

        $this->mailpit->fetchEmails();
    }

    /**
     * @param array<string, string> $createdById
     * @param array<string> $expectedIds
     */
    #[DataProvider('dataFetchEmailsSortsNewestFirst')]
    public function testFetchEmailsSortsNewestFirst(array $createdById, array $expectedIds): void
    {
        $messages = [];
        foreach ($createdById as $id => $created) {
            $messages[] = ['ID' => $id, 'Created' => $created];
        }

        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(self::response(json_encode(['messages' => $messages])));

        $this->mailpit->setClient($client);
        $this->mailpit->fetchEmails();

        self::assertSame($expectedIds, array_column($this->mailpit->getCurrentInbox(), 'ID'));
        self::assertSame($expectedIds, array_column($this->mailpit->getUnreadInbox(), 'ID'));
    }

    public static function dataFetchEmailsSortsNewestFirst(): iterable
    {
        yield 'Different days' => [
            [
                'middle' => '2023-09-16T19:18:33.164Z',
                'oldest' => '2023-09-15T19:18:33.164Z',
                'newest' => '2023-09-17T19:18:33.164Z',
            ],
            ['newest', 'middle', 'oldest'],
        ];

        yield 'Same second' => [
            [
                'oldest' => '2023-09-16T19:18:33.164Z',
                'newest' => '2023-09-16T19:18:33.49Z',
                'middle' => '2023-09-16T19:18:33.481Z',
            ],
            ['newest', 'middle', 'oldest'],
        ];

        yield 'Same time keeps the order of the server' => [
            [
                'first' => '2023-09-16T19:18:33.164Z',
                'second' => '2023-09-16T19:18:33.164Z',
                'newest' => '2023-09-16T19:18:34Z',
                'third' => '2023-09-16T19:18:33.164Z',
            ],
            ['newest', 'first', 'second', 'third'],
        ];
    }

    #[DataProvider('dataAccessInboxFor')]
    public function testAccessInboxFor(string $address, array $expectedInbox): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->accessInboxFor($address);

        self::assertEquals($expectedInbox, $this->mailpit->getCurrentInbox());
        self::assertEquals($expectedInbox, $this->mailpit->getUnreadInbox());
    }

    public static function dataAccessInboxFor(): iterable
    {
        $address1 = 'other-address@mail.ru';
        $decodedEmail = json_decode(self::$allMessagesJson, false)->messages;

        yield 'Mismatch address in "To", "Cc" and "Bcc"' => [$address1, []];

        $address2 = 'to@test.com';

        yield 'Match "To" only' => [$address2, $decodedEmail];

        $address3 = 'carbon@copy.ru';

        yield 'Match "Cc" only' => [$address3, $decodedEmail];

        $address4 = 'blind-carbon@copy.ru';

        yield 'Match "Bcc" only' => [$address4, $decodedEmail];

        yield 'Match part of address' => ['to@', $decodedEmail];

        yield 'Match part of name' => ['John', $decodedEmail];

        yield 'Match name and address' => ['John Doe <to@test.com>', $decodedEmail];

        yield 'Match quoted name and address' => ['"John Doe" <to@test.com>', $decodedEmail];

        yield 'Mismatch letter case' => ['TO@test.com', []];

        yield 'Mismatch sender' => ['from@test.com', []];
    }

    #[DataProvider('dataAccessInboxForTo')]
    public function testAccessInboxForTo(string $address, array $expectedInbox): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->accessInboxForTo($address);

        self::assertEquals($expectedInbox, $this->mailpit->getCurrentInbox());
        self::assertEquals($expectedInbox, $this->mailpit->getUnreadInbox());
    }

    public static function dataAccessInboxForTo(): iterable
    {
        $address1 = 'other-address@mail.ru';
        $decodedEmail = json_decode(self::$allMessagesJson, false)->messages;

        yield 'Mismatch address in "To"' => [$address1, []];

        $address2 = 'to@test.com';

        yield 'Match "To"' => [$address2, $decodedEmail];
    }

    #[DataProvider('dataAccessInboxForCc')]
    public function testAccessInboxForCc(string $address, array $expectedInbox): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->accessInboxForCc($address);

        self::assertEquals($expectedInbox, $this->mailpit->getCurrentInbox());
        self::assertEquals($expectedInbox, $this->mailpit->getUnreadInbox());
    }

    public static function dataAccessInboxForCc(): iterable
    {
        $address1 = 'other-address@mail.ru';
        $decodedEmail = json_decode(self::$allMessagesJson, false)->messages;

        yield 'Mismatch address in "Cc"' => [$address1, []];

        $address2 = 'carbon@copy.ru';

        yield 'Match "Cc"' => [$address2, $decodedEmail];
    }

    #[DataProvider('dataAccessInboxForBcc')]
    public function testAccessInboxForBcc(string $address, array $expectedInbox): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->accessInboxForBcc($address);

        self::assertEquals($expectedInbox, $this->mailpit->getCurrentInbox());
        self::assertEquals($expectedInbox, $this->mailpit->getUnreadInbox());
    }

    public static function dataAccessInboxForBcc(): iterable
    {
        $address1 = 'other-address@mail.ru';
        $decodedEmail = json_decode(self::$allMessagesJson, false)->messages;

        yield 'Mismatch address in "Cc"' => [$address1, []];

        $address2 = 'blind-carbon@copy.ru';

        yield 'Match "Bcc"' => [$address2, $decodedEmail];
    }

    public function testDeleteAllEmailsPositive(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::atLeastOnce())
            ->method('sendRequest')
            ->with(self::isRequest('DELETE', '/api/v1/messages'))
            ->willReturn(self::response(''));

        $this->mailpit->setClient($client);
        $this->mailpit->deleteAllEmails();
    }

    public function testDeleteAllEmailsNegative(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::atLeastOnce())
            ->method('sendRequest')
            ->with(self::isRequest('DELETE', '/api/v1/messages'))
            ->willThrowException(new \Exception('Test exception'));

        $this->mailpit->setClient($client);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Exception: Test exception');

        $this->mailpit->deleteAllEmails();
    }

    public function testOpenNextUnreadEmailPositive(): void
    {
        $client = $this->buildClient();
        $this->mailpit->setClient($client);
        $this->mailpit->fetchEmails();

        $this->mailpit->openNextUnreadEmail();

        self::assertEquals(json_decode(self::$singleMessageJson, false), $this->mailpit->getPropOpenedEmail());
    }

    public function testAssertionOpensNextUnreadEmail(): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();

        $this->mailpit->seeInOpenedEmailSubject('An email');

        self::assertSame([], $this->mailpit->getUnreadInbox());
    }

    public function testAssertionOpensNextAttachment(): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->openNextUnreadEmail();

        $this->mailpit->seeInFilenameOfOpenedAttachment('dummy.png');
    }

    public function testOpenNextUnreadEmailClosesAttachment(): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->openNextUnreadEmail();
        $this->mailpit->openNextAttachmentInOpenedEmail();

        $this->mailpit->setUnreadInbox($this->mailpit->getCurrentInbox());
        $this->mailpit->openNextUnreadEmail();

        self::assertNull($this->mailpit->getPropOpenedAttachment());
    }

    public function testAfterClosesEmailAndAttachment(): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->openNextUnreadEmail();
        $this->mailpit->openNextAttachmentInOpenedEmail();

        $this->mailpit->_after($this->createStub(TestInterface::class));

        self::assertNull($this->mailpit->getPropOpenedEmail());
        self::assertNull($this->mailpit->getPropOpenedAttachment());
    }

    public function testOpenNextUnreadEmailNegative(): void
    {
        $this->mailpit->setUnreadInbox([]);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Unread Inbox is Empty');

        $this->mailpit->openNextUnreadEmail();
    }

    public function testOpenNextAttachmentInOpenedEmailPositive(): void
    {
        $client = $this->buildClient();
        $this->mailpit->setClient($client);
        $this->mailpit->fetchEmails();
        $this->mailpit->openNextUnreadEmail();

        $this->mailpit->openNextAttachmentInOpenedEmail();

        self::assertEquals(json_decode(self::$singleAttachmentJson, false), $this->mailpit->getPropOpenedAttachment());
    }

    public function testOpenAttachmentsKeepsNumberOfAttachments(): void
    {
        $this->mailpit->setOpenedEmail((object)[
            'Attachments' => [(object)['FileName' => 'first.png'], (object)['FileName' => 'second.png']],
        ]);

        $this->mailpit->openNextAttachmentInOpenedEmail();
        $this->mailpit->seeInFilenameOfOpenedAttachment('first.png');
        $this->mailpit->haveNumberOfAttachmentsInOpenedEmail(2);

        $this->mailpit->openNextAttachmentInOpenedEmail();
        $this->mailpit->seeInFilenameOfOpenedAttachment('second.png');
        $this->mailpit->haveNumberOfAttachmentsInOpenedEmail(2);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('No more attachments in opened email');

        $this->mailpit->openNextAttachmentInOpenedEmail();
    }

    public function testOpenNextAttachmentInOpenedEmailNegative(): void
    {
        $this->mailpit->setOpenedEmail(json_decode(self::$singleMessageWithoutAttachmentsJson, false));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('No attachments in opened email');

        $this->mailpit->openNextAttachmentInOpenedEmail();
    }

    public function testOpenedAttachmentContent(): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->openNextUnreadEmail();
        $this->mailpit->openNextAttachmentInOpenedEmail();

        self::assertSame("\x00content\r\n", $this->mailpit->grabContentFromOpenedAttachment());
        $this->mailpit->seeInContentOfOpenedAttachment('content');

        $this->expectException(AssertionFailedError::class);

        $this->mailpit->seeInContentOfOpenedAttachment('missing');
    }

    public function testOpenedAttachmentContentFailsWhenUnavailable(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willThrowException(new \Exception('Test exception'));
        $this->mailpit->setClient($client);
        $this->mailpit->setOpenedEmail(json_decode(self::$singleMessageJson, false));
        $this->mailpit->openNextAttachmentInOpenedEmail();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Exception: Test exception');

        $this->mailpit->grabContentFromOpenedAttachment();
    }

    public function testGrabHeaderFromOpenedEmail()
    {
        $client = $this->buildClient();
        $this->mailpit->setClient($client);
        $this->mailpit->fetchEmails();
        $this->mailpit->openNextUnreadEmail();

        self::assertSame(
            [0 => 'high'],
            $this->mailpit->grabHeaderFromOpenedEmail('X-Priority')
        );
    }

    public function testGrabMissingHeaderFromOpenedEmail(): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->openNextUnreadEmail();

        self::assertSame([], $this->mailpit->grabHeaderFromOpenedEmail('X-Missing'));
    }

    public function testGetEmailPriority(): void
    {
        $email = (object)['headers' => (object)['X-Priority' => ['high']]];

        self::assertSame('high', $this->mailpit->getEmailPriority($email));
    }

    public function testGetEmailPriorityWithoutHeader(): void
    {
        $email = (object)['headers' => (object)[]];

        self::assertSame('', $this->mailpit->getEmailPriority($email));
    }

    public function testEmailBodyContainsTextAndHtml(): void
    {
        $this->openEmail('Plain Text', '<p>HTML Text</p>', "Content-Type: text/plain\r\n\r\nPlain Text");

        self::assertSame("Plain Text\r\n<p>HTML Text</p>", $this->mailpit->grabBodyFromEmail());
        $this->mailpit->seeInOpenedEmailBody('Plain Text');
        $this->mailpit->seeInOpenedEmailBody('<p>HTML Text</p>');
        $this->mailpit->dontSeeInOpenedEmailBody('missing');
        $this->mailpit->seeInEmailBody($this->mailpit->getPropOpenedEmail(), 'Plain Text');
        $this->mailpit->dontSeeInEmailBody($this->mailpit->getPropOpenedEmail(), 'missing');
    }

    public function testEmailBodyIgnoresGeneratedText(): void
    {
        $this->openEmail('Generated', '<p>Generated</p>', "Content-Type: text/html\r\n\r\n<p>Generated</p>");

        self::assertSame('<p>Generated</p>', $this->mailpit->grabBodyFromEmail());
        self::assertSame('<p>Generated</p>', $this->mailpit->grabBodyFromEmail('text/html'));
        self::assertNull($this->mailpit->grabBodyFromEmail('text/plain'));
        self::assertNull($this->mailpit->grabRealTextBodyFromEmail());
        self::assertSame('Generated', $this->mailpit->grabTextBodyFromEmail());
    }

    public function testEmailBodyWithoutHtml(): void
    {
        $this->openEmail('Plain Text', '', null);

        self::assertSame('Plain Text', $this->mailpit->grabBodyFromEmail());
        self::assertSame('Plain Text', $this->mailpit->grabBodyFromEmail('text/plain'));
        self::assertNull($this->mailpit->grabBodyFromEmail('text/html'));
        self::assertNull($this->mailpit->grabBodyFromEmail('image/png'));
    }

    #[DataProvider('dataGrabRealTextBody')]
    public function testGrabRealTextBody(string $source, ?string $expected): void
    {
        $this->openEmail('Text', '<p>Text</p>', $source);
        self::assertSame($expected, $this->mailpit->grabRealTextBodyFromEmail());

        $this->openEmail('Text', '<p>Text</p>', str_replace("\r\n", "\n", $source));
        self::assertSame($expected, $this->mailpit->grabRealTextBodyFromEmail());
    }

    public static function dataGrabRealTextBody(): iterable
    {
        $alternative = static fn (string $boundary, string $text): string =>
            "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n\r\n"
            . "--$boundary\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$text\r\n"
            . "--$boundary\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>Text</p>\r\n--$boundary--\r\n";
        $attachment = "Content-Type: text/plain; name=a.txt\r\nContent-Disposition: attachment; filename=a.txt\r\n\r\nfile\r\n";

        yield 'Alternative' => [$alternative('B', 'Text'), 'Text'];

        yield 'Alternative with empty text' => [$alternative('B', ''), null];

        yield 'HTML only' => ["Subject: x\r\nContent-Type: text/html\r\n\r\n<p>Text</p>", null];

        yield 'HTML with untyped part' => [
            "Content-Type: multipart/mixed; boundary=B\r\n\r\n--B\r\n\r\nuntyped\r\n--B\r\n"
            . "Content-Type: text/html\r\n\r\n<p>Text</p>\r\n--B--\r\n",
            null,
        ];

        yield 'HTML with text attachment' => [
            "Content-Type: multipart/mixed; boundary=B\r\n\r\npreamble\r\n--B\r\nContent-Type: text/html\r\n\r\n"
            . "<p>Text</p>\r\n--B\r\n" . $attachment . "--B--\r\nepilogue\r\n",
            null,
        ];

        yield 'Nested alternative with folded header and similar boundary' => [
            "Subject: x\r\ncontent-type: multipart/mixed;\r\n\tboundary=\"B\"\r\n\r\n--B\r\n"
            . $alternative('B-1', 'Text')
            . "\r\n--B\r\n" . $attachment . "--B--\r\n",
            'Text',
        ];
    }

    public function testGrabRealTextBodyFailsWhenSourceIsUnavailable(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willThrowException(new \Exception('Test exception'));
        $this->mailpit->setClient($client);
        $this->mailpit->setOpenedEmail((object)['ID' => 'id', 'Text' => 'Text', 'HTML' => '<p>Text</p>']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Exception: Test exception');

        $this->mailpit->grabRealTextBodyFromEmail();
    }

    public function testGrabHeadersFromEmail(): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->openNextUnreadEmail();

        self::assertSame(['X-Priority' => ['high']], $this->mailpit->grabHeadersFromEmail());
    }

    public function testSeeEmailPriority(): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->openNextUnreadEmail();

        $this->mailpit->seeInOpenedEmailPriority('high');
        $this->mailpit->dontSeeInOpenedEmailPriority('low');
        $this->mailpit->seeInEmailPriority($this->mailpit->getPropOpenedEmail(), 'high');
        $this->mailpit->dontSeeInEmailPriority($this->mailpit->getPropOpenedEmail(), 'low');
    }

    /**
     * @param null|string $source raw source, null if it must not be requested
     */
    private function openEmail(string $text, string $html, ?string $source): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($source === null ? self::never() : self::once())
            ->method('sendRequest')
            ->with(self::isRequest('GET', '/api/v1/message/id/raw'))
            ->willReturn(self::response((string)$source));

        $this->mailpit->setClient($client);
        $this->mailpit->setOpenedEmail((object)['ID' => 'id', 'Text' => $text, 'HTML' => $html]);
    }

    public function testClientExceptionNotExtendingExceptionFailsTest(): void
    {
        $error = new class ('Connection refused') extends Error implements ClientExceptionInterface {
        };
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willThrowException($error);

        $this->mailpit->setClient($client);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Exception: Connection refused');

        $this->mailpit->fetchEmails();
    }

    public function testErrorStatusFailsTest(): void
    {
        $this->mailpit->setUnreadInbox([(object)['ID' => '1']]);
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(self::response('', 404));

        $this->mailpit->setClient($client);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Exception: GET http://test:8888/api/v1/message/1 resulted in a 404 Not Found response');

        $this->mailpit->openNextUnreadEmail();
    }

    public function testUrlWithTrailingSlash(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->with(self::isRequest('GET', '/api/v1/messages?limit=1000000'))
            ->willReturn(self::response(self::$allMessagesJson));

        $mailpit = $this->createModule(['url' => self::URL . '/', 'port' => self::PORT], $client);
        $mailpit->fetchEmails();
    }

    /**
     * @param array $params Module config
     */
    #[DataProvider('dataMissingRequiredConfig')]
    public function testMissingRequiredConfigFailsBeforeAnyRequest(array $params): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('sendRequest');

        $this->expectException(ModuleConfigException::class);

        $this->createModule($params, $client);
    }

    public static function dataMissingRequiredConfig(): iterable
    {
        yield 'missing url' => [['port' => self::PORT]];

        yield 'missing port' => [['url' => self::URL]];
    }

    public function testModuleBuildsGuzzleClientFromConfig(): void
    {
        if (!class_exists(GuzzleClient::class)) {
            self::markTestSkipped('Guzzle is not installed');
        }

        $mailpit = $this->createModule([
            'url' => self::URL,
            'port' => self::PORT,
            'timeout' => '5',
            'guzzleRequestOptions' => ['headers' => ['X-Test' => 'yes']],
        ], null);

        $client = $mailpit->getClient();
        self::assertInstanceOf(GuzzleClient::class, $client);
        $config = (new ReflectionProperty(GuzzleClient::class, 'config'))->getValue($client);
        self::assertSame(5.0, $config['timeout']);
        self::assertSame('yes', $config['headers']['X-Test']);
        self::assertSame(['HTTP client: ' . GuzzleClient::class], $mailpit->debugMessages);
    }

    public function testModuleDiscoversClientWithoutGuzzle(): void
    {
        if (class_exists(GuzzleClient::class)) {
            self::markTestSkipped('Guzzle is installed, so the module builds a Guzzle client instead');
        }

        $mailpit = $this->createModule(['url' => self::URL, 'port' => self::PORT, 'timeout' => 5], null);

        $client = $mailpit->getClient();
        self::assertSame([
            'HTTP client: ' . get_class($client),
            'timeout and guzzleRequestOptions have no effect, the HTTP client was not built by the module from Guzzle',
        ], $mailpit->debugMessages);
    }

    public function testSuppliedClientIgnoresGuzzleSpecificConfig(): void
    {
        $client = $this->buildClient();

        $mailpit = $this->createModule([
            'url' => self::URL,
            'port' => self::PORT,
            'timeout' => 5,
            'guzzleRequestOptions' => ['headers' => ['X-Test' => 'yes']],
        ], $client);
        $mailpit->fetchEmails();

        self::assertCount(1, $mailpit->getCurrentInbox());
        self::assertSame([
            'HTTP client: ' . get_class($client),
            'timeout and guzzleRequestOptions have no effect, the HTTP client was not built by the module from Guzzle',
        ], $mailpit->debugMessages);
    }

    public function testSuppliedClientIsUsedInsteadOfGuzzleOrDiscovery(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->willReturn(self::response(self::$allMessagesJson));

        $mailpit = $this->createModule(['url' => self::URL, 'port' => self::PORT], $client);
        $mailpit->fetchEmails();

        self::assertSame($client, $mailpit->getClient());
        self::assertSame(['HTTP client: ' . get_class($client)], $mailpit->debugMessages);
    }

    public function testMissingRequestFactoryFailsTest(): void
    {
        $strategies = ClassDiscovery::getStrategies();
        ClassDiscovery::setStrategies([]);

        try {
            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage('No PSR-17 request factory found');

            $this->createModule(['url' => self::URL, 'port' => self::PORT], $this->createStub(ClientInterface::class));
        } finally {
            ClassDiscovery::setStrategies($strategies);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $params = [
            'url' => self::URL,
            'port' => self::PORT,
            'guzzleRequestOptions' => [
                'strict' => false,
            ],
        ];

        $this->mailpit = $this->createModule($params, $this->createStub(ClientInterface::class));
    }

    /**
     * @param array $params Module config
     * @param ClientInterface|null $client Client supplied through createHttpClient(), null keeps the default choice
     *
     * @return Mailpit Initialized module
     */
    private function createModule(array $params, ?ClientInterface $client): Mailpit
    {
        $mailpit = new class ($this->createStub(ModuleContainer::class), $params) extends Mailpit {
            public ?ClientInterface $suppliedClient = null;

            public array $debugMessages = [];

            public function getClient(): ClientInterface
            {
                return $this->mailpit;
            }

            public function setClient(ClientInterface $mailpit): void
            {
                $this->mailpit = $mailpit;
            }

            public function getEmailPriority($email): string
            {
                return parent::getEmailPriority($email);
            }

            public function getCurrentInbox(): array
            {
                return $this->currentInbox;
            }

            public function getUnreadInbox(): array
            {
                return $this->unreadInbox;
            }

            public function setUnreadInbox($inbox): void
            {
                $this->unreadInbox = $inbox;
            }

            public function setOpenedEmail($openedEmail): void
            {
                $this->openedEmail = $openedEmail;
            }

            public function getPropOpenedEmail()
            {
                return $this->openedEmail;
            }

            public function getPropOpenedAttachment()
            {
                return $this->openedAttachment;
            }

            protected function createHttpClient(): ClientInterface
            {
                return $this->suppliedClient ?? parent::createHttpClient();
            }

            protected function debugSection(string $title, mixed $msg): void
            {
                $this->debugMessages[] = $msg;
            }
        };
        $mailpit->suppliedClient = $client;
        $mailpit->_initialize();

        return $mailpit;
    }

    /**
     * @param string $method Expected HTTP method
     * @param string $path Expected API path
     *
     * @return Callback Constraint matching the request
     */
    private static function isRequest(string $method, string $path): Callback
    {
        return self::callback(static function (RequestInterface $request) use ($method, $path): bool {
            return $request->getMethod() === $method && (string)$request->getUri() === self::URL . ':' . self::PORT . $path;
        });
    }

    /**
     * @param string $body Response body
     * @param int $status Status code
     *
     * @return ResponseInterface Response
     */
    private static function response(string $body, int $status = 200): ResponseInterface
    {
        return Psr17FactoryDiscovery::findResponseFactory()
            ->createResponse($status)
            ->withBody(Psr17FactoryDiscovery::findStreamFactory()->createStream($body));
    }

    private function buildClient(): ClientInterface
    {
        $message = '/api/v1/message/fc5666d2-b7f2-4c53-a213-75029127887a';
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')
            ->willReturnCallback(static fn (RequestInterface $request): ResponseInterface => self::response(
                match ($request->getRequestTarget()) {
                    '/api/v1/messages?limit=1000000' => self::$allMessagesJson,
                    $message => self::$singleMessageJson,
                    $message . '/headers' => self::$singleHeaderJson,
                    $message . '/part/2' => "\x00content\r\n",
                }
            ));

        return $client;
    }
}
