<?php

namespace Codeception\Module\Tests;

use Codeception\Lib\ModuleContainer;
use Codeception\Module\Mailpit;
use Codeception\TestInterface;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Http\Factory\Guzzle\StreamFactory;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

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


    /** @var MockObject&Mailpit */
    private $mailpit;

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
        /** @var MockObject&ClientInterface $client */
        $client = $this->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->getMock();
        $client->expects(self::atLeastOnce())
            ->method('request')
            ->with('GET', '/api/v1/messages?limit=1000000')
            ->willThrowException(new \Exception('Test exception'));

        $this->mailpit->setClient($client);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Exception: Test exception');

        $this->mailpit->fetchEmails();
    }

    /**
     * @dataProvider dataFetchEmailsSortsNewestFirst
     *
     * @param array<string, string> $createdById
     * @param array<string> $expectedIds
     */
    public function testFetchEmailsSortsNewestFirst(array $createdById, array $expectedIds): void
    {
        $messages = [];
        foreach ($createdById as $id => $created) {
            $messages[] = ['ID' => $id, 'Created' => $created];
        }

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getBody')
            ->willReturn((new StreamFactory())->createStream(json_encode(['messages' => $messages])));
        $client = $this->createMock(Client::class);
        $client->method('request')->willReturn($response);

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

    /**
     * @dataProvider dataAccessInboxFor
     */
    public function testAccessInboxFor(string $address, array $expectedInbox): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->accessInboxFor($address);

        self::assertEquals($expectedInbox, $this->mailpit->getCurrentInbox());
        self::assertEquals($expectedInbox, $this->mailpit->getUnreadInbox());
    }

    public function dataAccessInboxFor(): iterable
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

    /**
     * @dataProvider dataAccessInboxForTo
     */
    public function testAccessInboxForTo(string $address, array $expectedInbox): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->accessInboxForTo($address);

        self::assertEquals($expectedInbox, $this->mailpit->getCurrentInbox());
        self::assertEquals($expectedInbox, $this->mailpit->getUnreadInbox());
    }

    public function dataAccessInboxForTo(): iterable
    {
        $address1 = 'other-address@mail.ru';
        $decodedEmail = json_decode(self::$allMessagesJson, false)->messages;

        yield 'Mismatch address in "To"' => [$address1, []];

        $address2 = 'to@test.com';

        yield 'Match "To"' => [$address2, $decodedEmail];
    }

    /**
     * @dataProvider dataAccessInboxForCc
     */
    public function testAccessInboxForCc(string $address, array $expectedInbox): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->accessInboxForCc($address);

        self::assertEquals($expectedInbox, $this->mailpit->getCurrentInbox());
        self::assertEquals($expectedInbox, $this->mailpit->getUnreadInbox());
    }

    public function dataAccessInboxForCc(): iterable
    {
        $address1 = 'other-address@mail.ru';
        $decodedEmail = json_decode(self::$allMessagesJson, false)->messages;

        yield 'Mismatch address in "Cc"' => [$address1, []];

        $address2 = 'carbon@copy.ru';

        yield 'Match "Cc"' => [$address2, $decodedEmail];
    }

    /**
     * @dataProvider dataAccessInboxForBcc
     */
    public function testAccessInboxForBcc(string $address, array $expectedInbox): void
    {
        $this->mailpit->setClient($this->buildClient());
        $this->mailpit->fetchEmails();
        $this->mailpit->accessInboxForBcc($address);

        self::assertEquals($expectedInbox, $this->mailpit->getCurrentInbox());
        self::assertEquals($expectedInbox, $this->mailpit->getUnreadInbox());
    }

    public function dataAccessInboxForBcc(): iterable
    {
        $address1 = 'other-address@mail.ru';
        $decodedEmail = json_decode(self::$allMessagesJson, false)->messages;

        yield 'Mismatch address in "Cc"' => [$address1, []];

        $address2 = 'blind-carbon@copy.ru';

        yield 'Match "Bcc"' => [$address2, $decodedEmail];
    }

    public function testDeleteAllEmailsPositive(): void
    {
        /** @var MockObject&ResponseInterface $response */
        $response = $this->getMockBuilder(ResponseInterface::class)
            ->disableOriginalConstructor()
            ->getMock();
        /** @var MockObject&ClientInterface $client */
        $client = $this->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->getMock();
        $client->expects(self::atLeastOnce())
            ->method('request')
            ->with('DELETE', '/api/v1/messages')
            ->willReturn($response);

        $this->mailpit->setClient($client);
        $this->mailpit->deleteAllEmails();
    }

    public function testDeleteAllEmailsNegative(): void
    {
        /** @var MockObject&ClientInterface $client */
        $client = $this->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->getMock();
        $client->expects(self::atLeastOnce())
            ->method('request')
            ->with('DELETE', '/api/v1/messages')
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

        $this->mailpit->_after($this->createMock(TestInterface::class));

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
        $client = $this->createMock(Client::class);
        $client->method('request')->willThrowException(new \Exception('Test exception'));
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

    /**
     * @dataProvider dataGrabRealTextBody
     */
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
        $client = $this->createMock(Client::class);
        $client->method('request')->willThrowException(new \Exception('Test exception'));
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
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getBody')->willReturn((new StreamFactory())->createStream((string)$source));
        $client = $this->createMock(Client::class);
        $client->expects($source === null ? self::never() : self::once())
            ->method('request')
            ->with('GET', '/api/v1/message/id/raw')
            ->willReturn($response);

        $this->mailpit->setClient($client);
        $this->mailpit->setOpenedEmail((object)['ID' => 'id', 'Text' => $text, 'HTML' => $html]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        /** @var MockObject&ModuleContainer $mockContainer */
        $mockContainer = $this->getMockBuilder(ModuleContainer::class)
            ->disableOriginalConstructor()
            ->getMock();
        $params = [
            'url' => self::URL,
            'port' => self::PORT,
            'guzzleRequestOptions' => [
                'strict' => false,
            ],
        ];

        $this->mailpit = new class ($mockContainer, $params) extends Mailpit {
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
        };
        $this->mailpit->_initialize();
    }

    protected function buildClient(): MockObject&ClientInterface
    {
        /** @var MockObject&ResponseInterface $allMessagesResponse */
        $allMessagesResponse = $this->getMockBuilder(ResponseInterface::class)
            ->disableOriginalConstructor()
            ->getMock();
        $allMessagesResponse
            ->method('getBody')
            ->willReturn((new StreamFactory())->createStream(self::$allMessagesJson));

        /** @var MockObject&ResponseInterface $singleMessageResponse */
        $singleMessageResponse = $this->getMockBuilder(ResponseInterface::class)
            ->disableOriginalConstructor()
            ->getMock();
        $singleMessageResponse
            ->method('getBody')
            ->willReturn((new StreamFactory())->createStream(self::$singleMessageJson));

        /** @var MockObject&ResponseInterface $singleHeaderResponse */
        $singleHeaderResponse = $this->getMockBuilder(ResponseInterface::class)
            ->disableOriginalConstructor()
            ->getMock();
        $singleHeaderResponse
            ->method('getBody')
            ->willReturn((new StreamFactory())->createStream(self::$singleHeaderJson));

        $attachmentResponse = $this->createMock(ResponseInterface::class);
        $attachmentResponse
            ->method('getBody')
            ->willReturn((new StreamFactory())->createStream("\x00content\r\n"));

        /** @var MockObject&ClientInterface $client */
        $client = $this->getMockBuilder(Client::class)
            ->disableOriginalConstructor()
            ->getMock();
        $client
            ->method('request')
            ->willReturnCallback(
                function (string $method, string $url) use ($allMessagesResponse, $singleMessageResponse, $singleHeaderResponse, $attachmentResponse): ResponseInterface {
                    switch ($url) {
                        case '/api/v1/messages?limit=1000000':
                            return $allMessagesResponse;
                        case '/api/v1/message/fc5666d2-b7f2-4c53-a213-75029127887a':
                            return $singleMessageResponse;
                        case '/api/v1/message/fc5666d2-b7f2-4c53-a213-75029127887a/headers':
                            return $singleHeaderResponse;
                        case '/api/v1/message/fc5666d2-b7f2-4c53-a213-75029127887a/part/2':
                            return $attachmentResponse;
                    }
                }
            );
        return $client;
    }
}
