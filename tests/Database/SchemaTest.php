<?php

declare(strict_types=1);

namespace App\Tests\Database;

use App\Database\Schema;
use App\Tests\DatabaseTestCase;
use PDOException;

final class SchemaTest extends DatabaseTestCase
{
    private const string UNIQUE_VIOLATION = '23505';
    private const string CHECK_VIOLATION = '23514';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create($this->pdo);
        $this->insertEnrolment('jane@example.com', 'MATH101', 'student');
    }

    public function testAcceptsSamePersonInAnotherCourse(): void
    {
        $this->insertEnrolment('jane@example.com', 'BIO150', 'student');

        self::assertSame(2, $this->countEnrolments());
    }

    public function testRefusesSecondRoleForSamePersonAndCourse(): void
    {
        $this->assertRefused(self::UNIQUE_VIOLATION, 'jane@example.com', 'MATH101', 'teacher', 'active');
    }

    public function testRefusesUnknownRole(): void
    {
        $this->assertRefused(self::CHECK_VIOLATION, 'bob@example.com', 'MATH101', 'tutor', 'active');
    }

    public function testRefusesUnknownStatus(): void
    {
        $this->assertRefused(self::CHECK_VIOLATION, 'bob@example.com', 'MATH101', 'student', 'pending');
    }

    private function assertRefused(
        string $sqlState,
        string $email,
        string $course,
        string $role,
        string $status,
    ): void {
        try {
            $this->insertEnrolment($email, $course, $role, $status);
        } catch (PDOException $e) {
            self::assertSame($sqlState, $e->getCode());
            self::assertSame(1, $this->countEnrolments());
            return;
        }

        self::fail('The database accepted the row.');
    }
}
