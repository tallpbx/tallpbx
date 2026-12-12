<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Services\FreeSwitchServiceInterface;
use Illuminate\Contracts\Console\Kernel;
use Modules\CallCenters\Models\Queue;

[$script, $slug, $callId, $kind] = $argv;
$root = dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$expectedQueue = null;
if ($kind === 'queue') {
    $tenant = Tenant::where('slug', $slug)->sole();
    $expectedQueue = Queue::withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)
        ->where('name', 'load_test_moh')->where('enabled', true)->sole()->runtimeName();
}

config(['freeswitch.subscribe_subclasses' => ['callcenter::info']]);
$esl = $app->make(FreeSwitchServiceInterface::class);
if (! $esl->connect()) {
    fwrite(STDERR, "Could not connect to the PBX event socket.\n");
    exit(2);
}
printf("switch-version=%s\n", trim($esl->api('version')));
$esl->subscribeToEvents(['CHANNEL_EXECUTE', 'CHANNEL_HANGUP_COMPLETE', 'PLAYBACK_STOP', 'DTMF', 'CUSTOM']);
printf("ready call-id=%s expected=%s\n", $callId, $expectedQueue ?? 'one announcement');
$deadline = microtime(true) + 20;
$prompts = 0;
$completedPrompts = 0;
$digits = '';
$queueStarts = [];
$session = null;

while (microtime(true) < $deadline && $esl->isConnected()) {
    $event = $esl->recvEvent();
    $headers = $event['headers'] ?? [];
    $uuid = $headers['Unique-ID'] ?? null;
    if ($uuid !== null && ($headers['variable_sip_call_id'] ?? null) === $callId) {
        $session = $uuid;
    }

    if ($session === null || $uuid !== $session) {
        continue;
    }

    if (($event['event_name'] ?? '') === 'CHANNEL_EXECUTE' && ($headers['Application'] ?? '') === 'playback'
        && basename($headers['Application-Data'] ?? '') === 'ivr-thank_you_for_calling.wav') {
        printf("announcement playback session=%s\n", $session);
        $prompts++;
    }

    if (($event['event_name'] ?? '') === 'PLAYBACK_STOP'
        && basename($headers['Playback-File-Path'] ?? '') === 'ivr-thank_you_for_calling.wav'
        && ($headers['Playback-Status'] ?? null) === 'done'
        && (int) ($headers['variable_playback_samples'] ?? 0) > 0) {
        printf("announcement playback complete session=%s\n", $session);
        $completedPrompts++;
    }

    if (($event['event_name'] ?? '') === 'DTMF') {
        $digit = $headers['DTMF-Digit'] ?? '';
        $digits .= $digit;
        printf("DTMF digit=%s session=%s\n", $digit, $session);
    }

    if (($headers['Event-Subclass'] ?? null) === 'callcenter::info'
        && ($headers['CC-Action'] ?? null) === 'member-queue-start'
        && ($headers['CC-Member-Session-UUID'] ?? null) === $session) {
        $queueStarts[] = $headers['CC-Queue'] ?? '';
        printf("member-queue-start queue=%s session=%s\n", end($queueStarts), $session);
    }

    if (($event['event_name'] ?? '') === 'CHANNEL_HANGUP_COMPLETE') {
        printf("hangup session=%s\n", $session);
        $passed = $expectedQueue === null
            ? $prompts === 1 && $completedPrompts === 1 && $queueStarts === []
            : $digits === '1' && $queueStarts === [$expectedQueue];
        if (! $passed) {
            fwrite(STDERR, $expectedQueue === null
                ? "Expected one completed announcement playback and no queue join.\n"
                : "Expected digit 1 and one member-queue-start event for the fixture queue and this call.\n");
        }
        exit($passed ? 0 : 1);
    }
}

fwrite(STDERR, "No hangup event for the SIP Call-ID.\n");
exit(2);
