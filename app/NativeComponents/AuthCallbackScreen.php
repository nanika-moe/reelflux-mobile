<?php

namespace App\NativeComponents;

use App\Services\ReelfluxSyncClient;
use Illuminate\View\View;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Facades\Dialog;
use Throwable;

class AuthCallbackScreen extends NativeComponent
{
    public string $status = 'processing';

    public bool $cancelled = false;

    public string $errorMessage = '';

    public function mount(): void
    {
        $error = trim((string) ($this->query('error') ?? ''));

        if ($error !== '') {
            $this->status = 'error';
            $this->cancelled = $this->isCancellationError($error);
            $this->errorMessage = $this->humanizeError($error);

            return;
        }

        $ott = trim((string) ($this->query('ott') ?? ''));

        if ($ott === '') {
            $this->status = 'error';
            $this->cancelled = false;
            $this->errorMessage = 'No sign-in token was received. Please try signing in again.';

            return;
        }

        $user = app(ReelfluxSyncClient::class)->completeSignInWithOneTimeToken($ott);

        if ($user === null) {
            $this->status = 'error';
            $this->cancelled = false;
            $this->errorMessage = 'Your sign-in link expired or could not be verified. Please try again.';

            return;
        }

        $this->showToast('Signed in with Google');
        $this->replace('/account');
    }

    public function signInWithGoogle(): void
    {
        app(ReelfluxSyncClient::class)->startGoogleSignIn();
    }

    public function backToAccount(): void
    {
        $this->replace('/account');
    }

    public function render(): View
    {
        return view('native.auth-callback-screen');
    }

    private function isCancellationError(string $error): bool
    {
        return in_array(strtolower($error), ['access_denied', 'cancelled', 'canceled'], true);
    }

    private function humanizeError(string $error): string
    {
        $normalized = strtolower($error);

        return match ($normalized) {
            'access_denied', 'cancelled', 'canceled' => 'Google sign-in was cancelled. You can continue using Reelflux on this device or try again.',
            'invalid_token', 'expired_token' => 'Your sign-in token expired. Please try signing in with Google again.',
            default => 'We could not complete Google sign-in right now. Please try again.',
        };
    }

    private function showToast(string $message): void
    {
        try {
            Dialog::toast($message);
        } catch (Throwable) {
            // Toast bridge may be unavailable off-device.
        }
    }
}
