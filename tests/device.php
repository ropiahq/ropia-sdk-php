<?php

declare(strict_types=1);

namespace Ropia\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Ropia\Device\Answers;
use Ropia\Device\SignedContext;
use Ropia\App;
use Ropia\Evaluation\Evaluator;
use Ropia\Options;
use Ropia\Ruleset\ConfigValues;
use Ropia\Ropia;
use stdClass;

/**
 * What a server SDK gives an app on a user's device, against the same pinned
 * answers and signatures the backend and the Node SDK are measured on. These
 * files are shared: a difference here is a difference between SDKs.
 */
function device(Suite $suite): void
{
    $directory = dirname(__DIR__) . '/conformance/v1/device';
    $suite->group('device/answers');
    foreach (['answers.json', 'answers-maintenance.json'] as $name) {
        /** @var object{document: object, cases: list<object>} $file */
        $file = json_decode((string) file_get_contents($directory . '/' . $name), false, 512, JSON_THROW_ON_ERROR);
        // Read the config values from the text, the way a real document is
        // read. Decoded into arrays they lose the difference between an empty
        // object and an empty list, and a device could be sent either.
        $text = (string) json_encode($file->document);
        $evaluator = new Evaluator(ConfigValues::inDocument((array) json_decode($text, true), $text));
        foreach ($file->cases as $case) {
            $built = Answers::build(
                $evaluator,
                (int) ($file->document->version ?? 0),
                (array) json_decode((string) json_encode($case->context ?? new stdClass()), true),
                $case->signed ?? true,
                new DateTimeImmutable($case->now),
            );
            $suite->same(
                written($case->expect),
                written(json_decode((string) json_encode($built))),
                $case->name,
            );
        }
    }

    $suite->group('device/signed contexts');
    /** @var array{signingSecret: string, cases: list<array<string, mixed>>} $signed */
    $signed = json_decode((string) file_get_contents($directory . '/signed-contexts.json'), true, 512, JSON_THROW_ON_ERROR);
    $secret = $signed['signingSecret'];
    foreach ($signed['cases'] as $case) {
        if ($case['call'] !== 'signature') {
            continue;
        }
        $body = SignedContext::base64url($case['payload']);
        $suite->same($case['expect']['body'], $body, $case['name'] . ': the encoded payload');
        $suite->same($case['expect']['signature'], SignedContext::signature($secret, $body), $case['name'] . ': the signature');
    }

    $deviceKey = 'rp_device_Qm9vdHN0cmFwRXhhbXBsZTEyMw';
    $at = new DateTimeImmutable('2026-12-01T09:00:00Z');
    $first = $signed['cases'][0]['expect'];
    $suite->same(
        $first['body'] . '.' . $first['signature'],
        SignedContext::sign($secret, $deviceKey, ['userId' => 'u-42', 'plan' => 'Pro'], 3600, $at),
        'signing these facts writes the string the shared suite pins',
    );
    $second = $signed['cases'][1]['expect'];
    $suite->same(
        $second['body'] . '.' . $second['signature'],
        SignedContext::sign($secret, $deviceKey, [], 3600, $at),
        'no facts at all is a map, not an empty list',
    );
    $suite->same(
        SignedContext::sign($secret, $deviceKey, ['plan' => 'Pro', 'userId' => 'u-42'], 3600, $at),
        SignedContext::sign($secret, $deviceKey, ['userId' => 'u-42', 'plan' => 'Pro'], 3600, $at),
        'the order the facts were written in does not change the signature',
    );

    $client = new Ropia(new Options(
        clientId: 'c',
        clientSecret: 's',
        app: new App('ropia-tests'),
        storeDirectory: scratch(),
        reportUsage: false,
        deviceKey: 'device',
        deviceSigningSecret: 'secret',
    ));
    $facts = [
        'z' => [[
            'z' => ['2' => 'two', '10' => 'ten', '01' => 'one'],
            'a' => [new stdClass(), [], 1.0, 1.5],
        ]],
        'a' => 'café/😀',
    ];
    // Go's devicekey.Sign and Node's signContext agree on these exact bytes.
    $suite->same(
        'eyJjbGllbnRJZCI6ImRldmljZSIsImNvbnRleHQiOnsiYSI6ImNhZsOpL_CfmIAiLCJ6IjpbeyJh'
        . 'Ijpbe30sW10sMSwxLjVdLCJ6Ijp7IjAxIjoib25lIiwiMTAiOiJ0ZW4iLCIyIjoidHdvIn19XX0s'
        . 'ImV4cGlyZXNBdCI6IjIwMjYtMTItMDFUMTA6MDA6MDBaIn0.af31c1afba1a68a0db3a180b4325'
        . '447e745e249cfdf155339362f417f2a2c21c',
        $client->signedContextForDevice($facts, now: $at),
        'signing sorts keys inside lists as text and keeps empty objects distinct from empty lists',
    );
    $client->close();

    $suite->group('device/refusals');
    foreach ([0, -1, SignedContext::MAX_SECONDS + 1] as $seconds) {
        $suite->check(
            raises(static fn () => SignedContext::sign($secret, $deviceKey, [], $seconds, $at), InvalidArgumentException::class),
            'a signature lasting ' . $seconds . ' seconds is refused',
        );
    }
    $suite->check(
        raises(static fn () => new Options(clientId: 'c', clientSecret: 's', app: new App('ropia-tests'), deviceKey: 'rp_device_x'), InvalidArgumentException::class),
        'a device key with no signing secret is refused',
    );
    $suite->check(
        raises(static fn () => new Options(clientId: 'c', clientSecret: 's', app: new App('ropia-tests'), deviceSigningSecret: 'rp_sign_x'), InvalidArgumentException::class),
        'a signing secret with no device key is refused',
    );

    $plain = new Ropia(new Options(clientId: 'c', clientSecret: 's', app: new App('ropia-tests'), baseUrl: 'https://api.example.test', storeDirectory: scratch()));
    $suite->check(
        raises(static fn () => $plain->answersForDevice(), LogicException::class),
        'answers before a ruleset has arrived say so rather than giving nothing',
    );
    $suite->check(
        raises(static fn () => $plain->signedContextForDevice(), LogicException::class),
        'signing without device credentials says what is missing',
    );
}

/** JSON with every key sorted at every depth, so two shapes compare by what they say. */
function written(mixed $value): string
{
    return (string) json_encode(ordered($value));
}

/** The same value with the keys of every object in ascending order. */
function ordered(mixed $value): mixed
{
    if (is_array($value)) {
        return array_map(ordered(...), $value);
    }
    if (!$value instanceof stdClass) {
        return $value;
    }
    $fields = get_object_vars($value);
    ksort($fields, SORT_STRING);

    return (object) array_map(ordered(...), $fields);
}

/** Whether calling this raises the exception named. */
function raises(callable $call, string $class): bool
{
    try {
        $call();
    } catch (\Throwable $raised) {
        return $raised instanceof $class;
    }

    return false;
}
