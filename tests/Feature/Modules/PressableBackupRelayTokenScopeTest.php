<?php

use Modules\Pressable\PressableBackupRelayAdapter;
use Modules\Pressable\PressableClient;

it('only sends the Pressable bearer token to the Pressable API host', function () {
    $adapter = new PressableBackupRelayAdapter(new PressableClient(baseUrl: 'https://my.pressable.com/v1'));

    expect($adapter->sendsToken('https://my.pressable.com/v1/sites/1/backups/2/download'))->toBeTrue()
        ->and($adapter->sendsToken('https://backups.example.net/site-1.zip'))->toBeFalse()
        ->and($adapter->sendsToken('https://my.pressable.com.example.net/x'))->toBeFalse()
        ->and($adapter->sendsToken('not a url'))->toBeFalse();
});
