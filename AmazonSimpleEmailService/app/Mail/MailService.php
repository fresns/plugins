<?php

/*
 * Fresns (https://fresns.org)
 * Copyright (C) 2021-Present Jevan Tang
 * Released under the Apache-2.0 License.
 */

namespace Plugins\AmazonSimpleEmailService\Mail;

use App\Helpers\ConfigHelper;
use App\Helpers\StrHelper;
use App\Models\TempVerifyCode;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MailService
{
    public static function makeMailCode($account, $templateId): array
    {
        try {
            $code = StrHelper::generateDigital();

            $data = [
                'type' => TempVerifyCode::TYPE_EMAIL,
                'account' => $account,
                'template_id' => $templateId,
                'code' => $code,
                'expired_at' => now()->addMinutes(15),
            ];

            $verifyCode = TempVerifyCode::create($data);

            if ($verifyCode) {
                return [
                    'code' => 0,
                    'message' => 'ok',
                    'data' => [
                        'emailCode' => $code,
                    ],
                ];
            }

            return [
                'code' => 10000,
                'message' => 'Verify code create error',
                'data' => null,
            ];
        } catch (\Error $error) {
            self::logError('makeMailCode', $error, $account);

            return [
                'code' => 10000,
                'message' => $error->getMessage(),
                'data' => null,
            ];
        }
    }

    // replace config from db setting
    public static function initMailSetting(): void
    {
        $amazon_ses_access_key_id = ConfigHelper::fresnsConfigByItemKey('amazon_ses_access_key_id');
        $amazon_ses_secret_access_key = ConfigHelper::fresnsConfigByItemKey('amazon_ses_secret_access_key');
        $amazon_ses_region = ConfigHelper::fresnsConfigByItemKey('amazon_ses_region');
        $from_address = ConfigHelper::fresnsConfigByItemKey('amazon_ses_from_mail');
        $from_name = ConfigHelper::fresnsConfigByItemKey('amazon_ses_from_name');

        $services = [
            'key' => $amazon_ses_access_key_id,
            'secret' => $amazon_ses_secret_access_key,
            'region' => $amazon_ses_region,
        ];
        $from = [
            'address' => $from_address,
            'name' => $from_name,
        ];

        config(['mail.default' => 'ses']);
        config(['services.ses' => array_merge(config('services.ses'), $services)]);
        config(['mail.from' => array_merge(config('mail.from'), $from)]);

        putenv('SSL_CERT_FILE=/etc/ssl/certs/ca-certificates.crt');
        putenv('SSL_CERT_DIR=/etc/ssl/certs/');
    }

    // write the failure reason to the log, never the secret access key
    public static function logError(string $action, \Throwable $error, ?string $email = null): void
    {
        $context = [
            'to' => $email ? Str::mask($email, '*', 1, max(strpos($email, '@') - 1, 1)) : null,
            'from' => config('mail.from.address'),
            'region' => config('services.ses.region'),
            'accessKeyId' => Str::mask((string) config('services.ses.key'), '*', 4, -4),
            'hasSecretKey' => filled(config('services.ses.secret')),
            'exception' => get_class($error),
            'file' => $error->getFile().':'.$error->getLine(),
        ];

        // Laravel wraps the AWS exception, the SES error details are in the previous one
        for ($previous = $error; $previous; $previous = $previous->getPrevious()) {
            if ($previous instanceof AwsException) {
                $context['awsErrorCode'] = $previous->getAwsErrorCode();
                $context['awsErrorType'] = $previous->getAwsErrorType();
                $context['awsStatusCode'] = $previous->getStatusCode();
                $context['awsRequestId'] = $previous->getAwsRequestId();
                break;
            }
        }

        Log::error("[AmazonSimpleEmailService] {$action} failed: {$error->getMessage()}", $context);
    }

    public static function getTemplateValue($templateId, $langTag): ?array
    {
        $templateValue = ConfigHelper::fresnsConfigByItemKey('verifycode_template'.$templateId);

        $templates = $templateValue['email']['templates'] ?? [];

        return StrHelper::languageContent($templates, $langTag);
    }
}
