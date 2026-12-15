<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Import\ImportOptions;
use EnrolmentSync\Import\Plan;
use EnrolmentSync\Import\RejectsWriter;

final class RejectsWriterTest extends ImportTestCase
{
    public function testWritesRejectedRowsWithTheirOriginalValues(): void
    {
        $file = $this->file(
            'E-Mail,' . substr(self::HEADER, strlen('email,')) . ",notes\n"
            . self::row(email: 'ok@example.com') . ",fine\n"
            . self::row(email: ' ANA@Example.com ', last: '') . ",\"a, \"\"b\"\"\"\n",
        );

        self::assertSame(
            'line,file_line,reason,message,E-Mail,' . substr(self::HEADER, strlen('email,')) . ",notes\r\n"
            . '2,3,missing_field,"last_name is empty"," ANA@Example.com ",Ana,,CS101,student,'
            . "2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00,\"a, \"\"b\"\"\"\r\n",
            $this->rejects($file),
        );
    }

    public function testFormulasAreNeutralised(): void
    {
        $csv = $this->rejects($this->csv(
            self::row(email: 'x', first: '=HYPERLINK(1)', last: '@SUM', course: '+1', role: '-2'),
        ));

        self::assertStringContainsString("x,'=HYPERLINK(1),'@SUM,'+1,'-2,2026-03-01T09:00:00", $csv);
    }

    private function rejects(string $file): string
    {
        return $this->service()->preview($file, new ImportOptions(), static function (Plan $plan): string {
            $stream = fopen('php://memory', 'w+b');
            self::assertNotFalse($stream);
            (new RejectsWriter())->write($plan, $stream);
            rewind($stream);

            return (string) stream_get_contents($stream);
        });
    }
}
