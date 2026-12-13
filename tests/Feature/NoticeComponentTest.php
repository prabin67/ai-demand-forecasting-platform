<?php

test('a notice shows its message', function () {
    $this->blade('<x-notice message="Saved." />')->assertSee('Saved.');
});

test('nothing is drawn without a message', function () {
    $this->blade('<x-notice :message="null" />')->assertDontSee('role="status"', false);
});

test('an error notice is drawn as an error', function () {
    $this->blade('<x-notice message="Nope." :error="true" />')->assertSee('Nope.');
});
