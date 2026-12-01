<?php

declare(strict_types=1);

namespace MySQLReplication\Tests\Unit\Gtid;

use MySQLReplication\Gtid\Gtid;
use MySQLReplication\Gtid\GtidCollection;
use PHPUnit\Framework\TestCase;

class GtidCollectionTest extends TestCase
{
    private GtidCollection $gtidCollection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gtidCollection = new GtidCollection();

        $this->gtidCollection->add(new Gtid('9b1c8d18-2a76-11e5-a26b-000c2976f3f3:1-177592'));
        $this->gtidCollection->add(new Gtid('BBBBBBBB-CCCC-FFFF-DDDD-AAAAAAAAAAAA:1'));
    }

    public function testShouldGetEncodedLength(): void
    {
        self::assertSame(88, $this->gtidCollection->getEncodedLength());
    }

    public function testShouldGetEncoded(): void
    {
        self::assertSame(
            '02000000000000009b1c8d182a7611e5a26b000c2976f3f301000000000000000100000000000000b9b5020000000000bbbbbbbbccccffffddddaaaaaaaaaaaa010000000000000001000000000000000200000000000000',
            bin2hex($this->gtidCollection->getEncoded())
        );
    }

    public function testShouldCreateCollection(): void
    {
        self::assertCount(1, GtidCollection::makeCollectionFromString('9b1c8d18-2a76-11e5-a26b-000c2976f3f3:1-177592'));
    }

    public function testShouldReadGtidExecutedWithSeveralUuids(): void
    {
        // MySQL formats @@GLOBAL.gtid_executed with a newline after each comma
        $collection = GtidCollection::makeCollectionFromString(
            "9b1c8d18-2a76-11e5-a26b-000c2976f3f3:1-5:7-9,\n041de05f-a36a-11e6-bc73-000c2976f3f3:1-8023"
        );

        self::assertCount(2, $collection);
        self::assertSame(strlen($collection->getEncoded()), $collection->getEncodedLength());
    }

    public function testShouldMergeExecutedTransactions(): void
    {
        $collection = GtidCollection::makeCollectionFromString('9B1C8D18-2A76-11E5-A26B-000C2976F3F3:1-3:7');

        $collection->merge(new Gtid('9b1c8d18-2a76-11e5-a26b-000c2976f3f3:5'));
        self::assertSame('9b1c8d18-2a76-11e5-a26b-000c2976f3f3:1-3:5:7', (string)$collection);

        $collection->merge(new Gtid('9b1c8d18-2a76-11e5-a26b-000c2976f3f3:4'));
        $collection->merge(new Gtid('9b1c8d18-2a76-11e5-a26b-000c2976f3f3:6'));
        $collection->merge(new Gtid('9b1c8d18-2a76-11e5-a26b-000c2976f3f3:2'));
        self::assertSame('9b1c8d18-2a76-11e5-a26b-000c2976f3f3:1-7', (string)$collection);

        $collection->merge(new Gtid('041de05f-a36a-11e6-bc73-000c2976f3f3:1'));
        self::assertSame(
            '9b1c8d18-2a76-11e5-a26b-000c2976f3f3:1-7,041de05f-a36a-11e6-bc73-000c2976f3f3:1',
            (string)$collection
        );
    }

    public function testShouldSkipBlankEntries(): void
    {
        $collection = GtidCollection::makeCollectionFromString("9b1c8d18-2a76-11e5-a26b-000c2976f3f3:1,\n");

        self::assertCount(1, $collection);
    }
}
