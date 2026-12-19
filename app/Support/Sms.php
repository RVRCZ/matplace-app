<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Text messages through sms-sluzba.cz (API LITE 3.0, the gate the old site used for its codes): one GET with the login,
 * the password, the number and the text; the answer is plain text and begins with 200 when the message was taken.
 * Off until `services.sms.login` and `.password` are set (SMS_LOGIN, SMS_PASSWORD): the pages then offer no phone.
 */
final class Sms
{
    public static function configured(): bool
    {
        $c = (array) config('services.sms');

        return ! empty($c['enabled']) && (string) ($c['login'] ?? '') !== '' && (string) ($c['password'] ?? '') !== '';
    }

    /**
     * A number as the gate wants it, digits with the country's code (420777123456), or null when it is no phone number.
     * Nine digits alone are a Czech number; +, 00 and spaces, dashes, dots and brackets are taken off.
     */
    public static function number(string $phone): ?string
    {
        $raw = trim($phone);
        if ($raw === '' || preg_match('/[^0-9+()\s.\-\/]/', $raw)) {
            return null;
        }
        $plus = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        }
        if (! $plus && strlen($digits) === 9) {
            $digits = '420'.$digits;
        } elseif (! $plus && ! (strlen($digits) === 12 && (str_starts_with($digits, '420') || str_starts_with($digits, '421')))) {
            return null;
        }
        if (strlen($digits) < 10 || strlen($digits) > 15 || $digits[0] === '0') {
            return null;
        }
        // a Czech number has nine digits and begins with 6 or 7 when it is a mobile phone (a land line takes no message)
        if (str_starts_with($digits, '420') && ! preg_match('/^420[67]\d{8}$/', $digits)) {
            return null;
        }

        return $digits;
    }

    /** One message; true when the gate took it. Never throws: a message that did not go is logged (without the password). */
    public static function send(string $phone, string $text): bool
    {
        $number = self::number($phone);
        if (! self::configured() || $number === null) {
            return false;
        }
        $c = (array) config('services.sms');
        try {
            $res = Http::timeout((int) ($c['timeout'] ?? 8))->get((string) $c['endpoint'], [
                'login' => $c['login'], 'password' => $c['password'], 'number' => '+'.$number,
                // the gate's plain alphabet: no diacritics, one message of 160 signs
                'text' => Str::limit(Str::ascii($text), 300, ''),
            ]);
            $answer = trim((string) $res->body());
            if ($res->ok() && str_starts_with($answer, '200')) {
                return true;
            }
            Log::warning('A text message was not taken by the gate', ['status' => $res->status(), 'answer' => mb_substr($answer, 0, 120), 'to' => substr($number, 0, 5).'…']);
        } catch (\Throwable $e) {
            Log::warning('The text message gate did not answer', ['error' => mb_substr(preg_replace('/password=[^&\s]+/', 'password=…', $e->getMessage()) ?? '', 0, 160)]);
        }

        return false;
    }
}
