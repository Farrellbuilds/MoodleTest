<?php

declare(strict_types=1);

namespace App\Import;

use DateInterval;
use DateTimeImmutable;

final class RowValidator
{
    private const array ROLES = ['student', 'teacher', 'assistant'];
    private const array STATUSES = ['active', 'suspended'];

    private readonly DateTimeImmutable $latestSourceUpdate;

    /**
     * @param list<string> $header normalised column names, in file order
     */
    public function __construct(private readonly array $header, DateTimeImmutable $now)
    {
        // One day of margin, because the source system's clock can differ from ours.
        $this->latestSourceUpdate = $now->add(new DateInterval('P1D'));
    }

    public function check(RawRow $row): CheckedRow
    {
        $expected = count($this->header);
        $found = count($row->fields);

        if ($found !== $expected) {
            // The values may be in the wrong columns, so none of them can be trusted.
            $message = "expected $expected values, found $found";

            return new CheckedRow($row, [new RowError(Reason::MissingField, $message)]);
        }

        $fields = array_combine($this->header, $row->fields);
        $errors = [];
        $valid = [];

        foreach (CsvReader::REQUIRED_COLUMNS as $column) {
            $result = $this->checkValue($column, $fields[$column]);

            if ($result instanceof RowError) {
                $errors[] = $result;
                $result = null;
            }

            $valid[$column] = $result;
        }

        if (
            $valid['starts_at'] !== null
            && $valid['ends_at'] !== null
            && $valid['ends_at'] < $valid['starts_at']
        ) {
            $errors[] = new RowError(Reason::EndsBeforeStart, 'ends_at is before starts_at');
        }

        // usort() keeps the column order for errors with the same reason.
        usort($errors, static fn (RowError $a, RowError $b): int => $a->reason->rank() <=> $b->reason->rank());

        return new CheckedRow(
            raw: $row,
            errors: $errors,
            email: $valid['email'],
            firstName: $valid['first_name'],
            lastName: $valid['last_name'],
            courseCode: $valid['course_code'],
            role: $valid['role'],
            startsAt: $valid['starts_at'],
            endsAt: $valid['ends_at'],
            status: $valid['status'],
            sourceUpdatedAt: $valid['source_updated_at'],
        );
    }

    /**
     * @return string|DateTimeImmutable|RowError the cleaned value, or what is wrong with it
     */
    private function checkValue(string $column, string $rawValue): string|DateTimeImmutable|RowError
    {
        $value = match ($column) {
            'email' => Normaliser::email($rawValue),
            'first_name', 'last_name' => Normaliser::name($rawValue),
            'course_code' => Normaliser::courseCode($rawValue),
            'role', 'status' => Normaliser::keyword($rawValue),
            default => Normaliser::spaces($rawValue),
        };

        if ($value === '') {
            return new RowError(Reason::MissingField, "$column is empty");
        }

        return match ($column) {
            'email' => self::checkEmail($value),
            'role' => self::checkAllowed($column, $value, self::ROLES),
            'status' => self::checkAllowed($column, $value, self::STATUSES),
            'starts_at', 'ends_at' => self::checkDate($column, $value),
            'source_updated_at' => $this->checkSourceUpdatedAt($value),
            default => $value,
        };
    }

    private static function checkEmail(string $value): string|RowError
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) === false
            ? new RowError(Reason::InvalidEmail, "email \"$value\" is not valid")
            : $value;
    }

    /**
     * @param list<string> $allowed
     */
    private static function checkAllowed(string $column, string $value, array $allowed): string|RowError
    {
        // The brief has no reason code for a value outside the list; missing_field is the closest one.
        return in_array($value, $allowed, true)
            ? $value
            : new RowError(Reason::MissingField, "$column \"$value\" is not one of " . implode(', ', $allowed));
    }

    private static function checkDate(string $column, string $value): DateTimeImmutable|RowError
    {
        return AucklandTime::toUtc($value)
            ?? new RowError(Reason::BadDate, "$column \"$value\" is not a valid Auckland date and time");
    }

    private function checkSourceUpdatedAt(string $value): DateTimeImmutable|RowError
    {
        $date = self::checkDate('source_updated_at', $value);

        return $date instanceof DateTimeImmutable && $date > $this->latestSourceUpdate
            ? new RowError(Reason::BadDate, "source_updated_at \"$value\" is more than 1 day in the future")
            : $date;
    }
}
