<?php

namespace Tests\Unit\Support;

use App\Support\ServerMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServerMessageTest extends TestCase
{
    #[DataProvider('messages')]
    public function test_a_message_keeps_its_reason_without_what_opens_the_server(string $message, string $expected): void
    {
        $this->assertSame($expected, ServerMessage::clean($message));
        $this->assertSame($expected, ServerMessage::clean($expected), 'A message cleaned twice stays the same.');
    }

    public static function messages(): array
    {
        return [
            'key in an address' => [
                'cURL error 28: Operation timed out for https://panel.example.com:4085/index.php?act=addvs&adminapikey=x7Kq2 after 30 s',
                'cURL error 28: Operation timed out for https://panel.example.com:4085/index.php after 30 s',
            ],
            'key alone in an address' => ['Cannot reach https://panel.example.com/api?x7Kq2', 'Cannot reach https://panel.example.com/api'],
            'key in the anchor of an address' => ['Cannot reach https://panel.example.com/login#session=x7Kq2', 'Cannot reach https://panel.example.com/login'],
            'key in a path without host' => ['GET /json-api/listaccts?key=x7Kq2 returned 403', 'GET /json-api/listaccts returned 403'],
            'user and password in an address' => ['Could not resolve https://root:x7@Kq2@panel.example.com/api', 'Could not resolve https://panel.example.com/api'],
            'token as the user of an address' => ['Refused by https://x7Kq2@panel.example.com', 'Refused by https://panel.example.com'],
            'escaped address' => ['{"url":"https:\/\/root:x7Kq2@panel.example.com\/api"}', '{"url":"https:\/\/panel.example.com\/api"}'],
            'client error' => [
                "Client error: `POST https://panel.example.com/api?api_token=x7Kq2` resulted in a `401 Unauthorized` response:\n{\"error\":\"Quota reached\"}",
                "Client error: `POST https://panel.example.com/api` resulted in a `401 Unauthorized` response:\n{\"error\":\"Quota reached\"}",
            ],
            'authorization header' => ['401 from panel.example.com, Authorization: Bearer x7Kq2 refused', '401 from panel.example.com, Authorization: *** refused'],
            'authorization header of a panel' => ['Authorization: PVEAPIToken=root@pam!cms=x7Kq2 refused', 'Authorization: *** refused'],
            'authorization header with a user' => ['Authorization: WHM root:x7Kq2', 'Authorization: ***'],
            'authorization header with a digest' => ["Authorization: Digest username=\"root\", response=\"x7Kq2\"\nHTTP 401", "Authorization: ***\nHTTP 401"],
            'authorization header in a list' => ['{"Authorization":["Bearer x7Kq2"],"Host":"panel.example.com"}', '{"Authorization":["***"],"Host":"panel.example.com"}'],
            'bearer out of its header' => ['Token Bearer x7Kq2x7Kq2 refused', 'Token Bearer *** refused'],
            'named parameter' => ['Account refused: user=bob password=x7Kq2 plan=basic', 'Account refused: user=bob password=*** plan=basic'],
            'named parameter of a form' => ['act=create&rootpass=x7Kq2&host=vps1', 'act=create&rootpass=***&host=vps1'],
            'short name of a password' => ['adminapipass=x7Kq2 db_pwd=x7Kq2 bypass=1', 'adminapipass=*** db_pwd=*** bypass=1'],
            'named parameter in a json body' => ['{"status":422,"password":"x7 K\"q2","error":"Quota reached"}', '{"status":422,"password":***,"error":"Quota reached"}'],
            'named parameter in an escaped json body' => ['{\"api_key\":\"x7Kq2\",\"error\":\"Quota reached\"}', '{\"api_key\":***,\"error\":\"Quota reached\"}'],
            'named parameter cut before its end' => ['{"password":"x7Kq2', '{"password":***'],
            'named header' => ['X-Auth-Token: x7Kq2 refused, X-Api-Key: x7Kq2 refused', 'X-Auth-Token: *** refused, X-Api-Key: *** refused'],
            'field of an array' => ['data[password]=x7Kq2 refused', 'data[password]=*** refused'],
        ];
    }

    #[DataProvider('plainMessages')]
    public function test_a_message_with_nothing_to_remove_stays_the_same(string $message): void
    {
        $this->assertSame($message, ServerMessage::clean($message));
    }

    public static function plainMessages(): array
    {
        return array_map(fn (string $message) => [$message], [
            'empty' => '',
            'plain reason' => 'No free address on node 3',
            'accents and tags' => "Quota <b>atteint</b> : 5 comptes, déjà créés l'an dernier",
            'other encoding' => "Quota d\xE9pass\xE9",
            'status and address' => '503 Service Unavailable at https://panel.example.com:8006/api2/json/nodes (node3@cluster)',
            'help page' => 'cURL error 60: see https://curl.haxx.se/libcurl/c/libcurl-errors.html#60 for more',
            'validation' => 'The password field is required. Password: too short. Token: expired',
            'fields refused by the panel' => '{"errors":{"password":["The password must be at least 8 characters."]},"status":422}',
            'authentication required' => 'Bearer authentication required, authorization failed',
            'question' => 'Is the node down? Try again later',
            'email' => 'Account bob@example.com already exists',
        ]);
    }
}
