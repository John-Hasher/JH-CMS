<?php
declare(strict_types=1);

namespace JH\Security;

use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\DNSCheckValidation;
use Egulias\EmailValidator\Validation\MultipleValidationWithAnd;
use Egulias\EmailValidator\Validation\NoRFCWarningsValidation;
use Egulias\EmailValidator\Validation\RFCValidation;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Reusable declarative input validation backed by symfony/validator,
 * egulias/email-validator, and mlocati/ip-lib (via IpGuard).
 */
final class InputValidator
{
    private static ?ValidatorInterface $validator = null;
    private static ?EmailValidator $emailValidator = null;

    private static function validator(): ValidatorInterface
    {
        return self::$validator ??= Validation::createValidator();
    }

    private static function emailValidator(): EmailValidator
    {
        return self::$emailValidator ??= new EmailValidator();
    }

    /**
     * Validate an associative array against a map of field => Constraint|list<Constraint>.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $rules
     * @return list<string>
     */
    public static function validate(array $data, array $rules): array
    {
        $violations = self::validator()->validate($data, new Assert\Collection(
            fields: $rules,
            allowExtraFields: true,
        ));

        $errors = [];
        /** @var ConstraintViolationInterface $violation */
        foreach ($violations as $violation) {
            $field = trim($violation->getPropertyPath(), '[]');
            $errors[] = $field !== '' ? "{$field}: {$violation->getMessage()}" : (string) $violation->getMessage();
        }
        return $errors;
    }

    public static function isValidEmail(string $email, bool $checkDns = false): bool
    {
        $email = trim($email);
        if ($email === '') {
            return false;
        }
        $checks = [new RFCValidation(), new NoRFCWarningsValidation()];
        if ($checkDns) {
            $checks[] = new DNSCheckValidation();
        }
        return self::emailValidator()->isValid($email, new MultipleValidationWithAnd($checks));
    }

    public static function isValidHttpsUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }
        return self::validator()->validate($url, [new Assert\Url(protocols: ['https'], requireTld: true)])->count() === 0;
    }

    public static function isSafeWebhookUrl(string $url, bool $resolveDns = true): bool
    {
        return self::isValidHttpsUrl($url) && IpGuard::isPublicUrl($url, ['https'], $resolveDns);
    }

    public static function checkString(string $text, int $min, int $max, bool $alphanum = false): bool
    {
        if (!self::checkLength($text, $min, $max)) {
            return false;
        }
        return !$alphanum || preg_match('/^[A-Za-z0-9 ]+$/', $text) === 1;
    }

    public static function checkLength(string $text, ?int $min = null, ?int $max = null): bool
    {
        $len = mb_strlen($text, 'UTF-8');
        if ($min !== null && $len < $min) {
            return false;
        }
        if ($max !== null && $len > $max) {
            return false;
        }
        return true;
    }

    public static function isValidId(mixed $id): bool
    {
        return !\is_bool($id) && filter_var($id, FILTER_VALIDATE_INT) !== false && (int) $id > 0;
    }
}
