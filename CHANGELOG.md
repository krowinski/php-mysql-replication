# Release Notes

## Unreleased

- Change (breaking): PHP 8.3 is the minimum, 8.2 is no longer supported
- Fix: the first query on a control connection the server had dropped no longer stops the stream; it is repeated on a new connection
- Fix: semi-sync acknowledgements did not reach MySQL 9.7 and 26.x: the replica now also announces itself as `@rpl_semi_sync_replica`
- Fix (breaking): numbers inside JSON columns are JSON numbers again. A document that is one number, and numbers not inlined in an array or object, came out as strings (`"100000"`, `"1.5"`, `"null"` for a null document). Doubles keep full precision. `DECIMAL` values stay strings
- Fix: object keys and control characters in JSON strings are escaped, so the output is always valid JSON
- New: compressed transactions (`binlog_transaction_compression`) are decoded when `ext-zstd` is installed
- New: partial JSON updates (`binlog_row_value_options=PARTIAL_JSON`) arrive as `PartialUpdateRowsDTO`, an update whose edited columns hold a `PartialJsonUpdate`
- New: TLS for both connections (`ssl`, `sslVerify`, `sslCa`, client certificate), full `caching_sha2_password` authentication over TLS or a Unix socket
- New: Unix sockets (`host` as `unix:///path`) and IPv6
- Change (breaking): the transport uses PHP streams. A failed read no longer carries the socket `errno` as the exception code, and a partly received packet no longer gets a second read timeout. `ext-sockets` is optional
- Change (breaking): `BinLogSocketConnect` no longer swallows the first event of the stream, so every connection now starts with a `ROTATE` event
- Change (breaking): events whose row changes cannot be decoded now throw `UndecodableEventException` instead of being dropped: partial JSON updates, compressed transactions, MariaDB compressed events and rows without a table map. `skipUndecodableEvents` skips them with a warning
- Fix: `DECIMAL`, date and time values inside JSON no longer throw "Unknown JSON type: 15"
- Change (breaking): on MariaDB the replica always announces `@mariadb_slave_capability = 4`. A stream started from file and position now gets MariaDB GTID events instead of `BEGIN` queries
- Change (breaking): `getMariaDbGtid()` returns `domain-server-sequence` for every domain instead of the last sequence number, and stays empty when the stream was started from file and position
- Fix: on MariaDB an XA transaction broke a stream started from file and position
- Change (breaking): `BinLogCurrent` is now a checkpoint that moves only when a transaction or DDL statement ends, instead of after every event. Resuming from the middle of a transaction could silently skip its rows
- Change (breaking): `getGtid()` returns the whole executed GTID set instead of the last transaction, and stays empty when the stream was started from file and position
- Change (breaking): `BinLogSocketConnect::sendSemiSyncAck()` takes the position to acknowledge
- Fix: starting from a GTID set with several intervals for one UUID sent a wrong data length
- Fix: a GTID set with several UUIDs, as MySQL formats `gtid_executed`, was rejected
- Change: `TIME(n)` and `TIMESTAMP(n)` fractions always have six digits, so a zero fraction is now `.000000` instead of `.0` and `.012` is now `.012000` instead of `.12000` (#162)
- Change: `TIME` values can be negative or over 24 hours, e.g. `-01:02:03` and `30:00:00` instead of `01:02:03` and `06:00:00` (#162)

## [v10.0.0](https://github.com/krowinski/php-mysql-replication/releases/tag/v10.0.0) (2026-07-08)

- Fix typo in attribute list by @maxxer (#139)
- Fix databases and tables check by @janpalacky (#140)
- Provide access to BinLogCurrent on the connection by @hufman (#142)
- Fix Datetime2 microseconds formatting by @hufman (#141)
- Support PHP 8.5 in CI by @DZunke (#145)
- Add missing MySQL 8.0+ binlog event types (36-42) by @cyppe (#143)
- Support Symfony 8 by @DZunke (#144)
- Parse unsigned int32 values from json by @janpalacky (#147)
- Fix: drain caching_sha2_password AuthMoreData+OK in switchAuth() by @JacobStephens2 (#148)
- Feat: added more versions to check by @krowinski (#121)
- Refactor edge case handling, enhance tests, and add MariaDB support by @krowinski (#151)

## [v9.0.0](https://github.com/krowinski/php-mysql-replication/releases/tag/v9.0.0) (2025-09-17)

- Utilize matrix for testing multiple mysql versions by @DZunke (#119)
- Add regular expression matching support for `checkDatabasesOnly`/`checkTablesOnly` by @Moln (#129)
- Update logging level to debug by @huangdijia (#126)
- Fix: Utilize correct cache action version in CI by @DZunke (#135)
- Chore: deprecation constructor argument must explicit nullable by @DZunke (#134)
- Run tests with multiple php and mysql versions by @cgrabenstein (#136)
- Fix ROWS_QUERY event parsing long queries by @DZunke (#117)
- Fix MySQL 8.4.0 and DBAL 4.x compatibility issues by @cyppe (#137)
- Add runWithStopCheck to replication factory by @DZunke (#138)

## [v8.1.0](https://github.com/krowinski/php-mysql-replication/releases/tag/v8.1.0) (2024-03-13)

- Update and extend links to mysql documentation by @DZunke (#106)
- Fix: Symfony Backward Compatibility by @DZunke (#113)
- Implement rows query event by @DZunke (#112)

## [v8.0.1](https://github.com/krowinski/php-mysql-replication/releases/tag/v8.0.1) (2024-01-31)

- Added: auto authorisation packet switching

## [v8.0.0](https://github.com/krowinski/php-mysql-replication/releases/tag/v8.0.0) (2024-01-29)

- Change: drop support for < 8.2
- Change: moved to enums, promoted properties
- Added: logger for more socket info
- Added: slave_uuid support (#99)
- Change: EventInfo->id is now EventInfo->serverId (#83)
- Change: config no longer static (#94)
- Chore: typos in README/code
- Chore: replace/remove old dead doc urls from code
- Chore: changed variables to underscore 
- Added: support caching_sha2_password (#102)
- Change: BinLogServerInfo static calls removed also added method getServerInfo to MySQLReplicationFactory 
- Change: type of bin log position is now string as it can be bigger then php can hande 2^64-1 (#84) 

## v7.0.1 (2021-03-09)

 - Fixed negative number handling (#80)

## v7.0.0 (2021-01-24)

- Change: added support doctrine/dbal to ^3.0 (#75)(#73)
- Change: dropped support for <= 7.2 (#75)
- Added: test cases for PHP 7.3 and 7.4 (#75)
- Fixed: scale length in decimals values (#76)
- Added: added tests for php 8.0 

## v6.2.4 (2020-09-12)

- Change: type from int to float for heartbeat period (#70)
- Fixed: event dispatcher interface in Event.php #(69)

## v6.2.3 (2020-09-03)

- Fixed: use provided event dispatcher (#67)

## v6.2.2 (2020-04-15)

- Fixed: varchars table length should be read as unsigned int (#63)

## v6.2.1 (2020-03-24)
- Fixed: maraidb bad binlog when parsing event (#62)
- Added: BinLogServerInfo::getRevision()

## v6.2.0 (2020-02-18)
- Added symfony 5 support #61
- Removed support for symfony 2.3

## v6.1.0 (2020-02-12)
- Added: more support for json data like JSON_REPLACE, JSON_SET, JSON_REMOVE

## v6.0.2 (2019-08-14)
- Added: travis mariadb 10 and 10.1 tests  

## v6.0.1 (2019-07-30)
- Fixed: getDatetime2 not reads fsp when date is wrong (#54)
 
## v6.0.0 (2019-07-08)
- Removed: support for lesser then php7
- Added: strong and string types 
- Changed: ConfigFactory removed and method make form array moved to Config
- Changed: MariaDbGtidLogDTO replaced getSequenceNumber with getMariaDbGtid
- Fixed: Insert NULL in a boolean column returns no rows
- Fixed: float problem about time field type
- Fixed: column order
- Changed: getFields and getMasterStatus returns no VO
- Changed: Column to ColumnDTO and added ColumnDTOCollection 
- Changed: replaced getFields with getColumnDTOCollection in TableMap
- Added: more compatibility for mysql 5.5, 5.6, 5.7, maria 10 and 8.0 
- Removed: makeConfigFromArray

## v5.0.6 (2019-02-05)
- Fixed json with slash (#48)
- Fixed disabling events that are needed (#46)
- Changed to @inherit phpdoc in jsonSerialize methods
- Removed unused exceptions from phpdoc
- Changed moved wiki do readme
- Changed added missing php extensions to composer.json

## v5.0.5 (2018-11-11)
- Fixed support to receive more than 16MB + tests 

## v5.0.4 (2018-08-10)
- Added support to receive more than 16MB

## v5.0.3 (2018-08-07)
- Added symfony 4.0 compatibility in composer

## v5.0.3 (2018-08-07)
- Added symfony 4.0 compatibility in composer

## v5.0.2 (2018-06-22)
- Added checking for eof (#42)
- Added support for column type 11 - TIME (mysql 5.5 only) (#41) 

## v5.0.1 (2018-05-29)
- Added tests now include php 7.2 and MariaDb 10.3
- Added truncate table test (#37)
- Added MariaDb events ids to const
- Added filtering dummy events generated by MariaDB
- Added missing throws in BasicTest

## v5.0.0 (2018-04-27)
- Removed unused classes from code and merged some classes to one class
- Added ability in MySQLReplicationFactory to provide implementations interfaces in constructor. This will give ability to replace default classes to your own
- Added Config to MySQLReplicationFactory constructor (#35)
- Changed register subscriber to accept interface of EventSubscriberInterface over EventSubscribers class (#36)
- Changed moved exception messages to main exception class 
- Changed psr-2 "elseif " replaced to "else if"
- Fixed 5.7 json column deserialization for null value + tests
- Changed minor refactoring in classes 
                                                         
## v4.0.0 (2018-03-10)
- Removed unused (probably?) classes ConfigService, BinaryDataReaderService
- Changed Event class broke into smaller methods to be cleaner
- Added some unit test
- Added BinLogCurrent to keep current binlogFile, binlog position and gtid also added example how to resume script based on this data
- Moved to php 5.6 sorry.. the future is now ;)

## v3.0.1 (2017-08-16)
- Fixed in config filter_var validation if 0 given
- Changed if bin log and bin log file not given then use master otherwise given data will be send to master
- Fixed isCheckSum mysql returns string NONE not an empty array and mariaDbGtid fix  (tx to @kobi97)
- Added travis mysql 5.6 and 5.7 env 
- Removed mariaDB support for query event 
- Fixed clear table map cache after rotate event

## v3.0.0 (2017-07-14)
- Added Cache interfaces for table info
- Changed examples to use ConfigBuilder
- Changed BinLogSocketConnect to separate sockets handling to another class + added interface for socket class
- Changed tests namespace to MySQLReplication
- Changed all exception messages moved to MySQLReplicationException
- Added CHANGELOG.md
- Simplify many classes and removed some of them 
- Added decorators for server version recognition
- Changed if datetime not recognised will return null (0000-00-00 00:00:00 is invalid date) 
- Added 'custom' param to config if some custom params must be set in extended/implemented own classes
- Added new tests
- Changed Repository $schema to $database
- Changed - YEAR = 0 will return null not 1900
- Removed Exception from Columns class
- Added format description event
- Changed inserts to not existing tables/columns will be returned as WriteEvent with empty Fields (see BasicTest::shouldGetWriteEventDropTable) 
- Changed TABLE_MAP_EVENT will no longer appear after adding events to only/ignore configuration 
- Fixed events with dropped columns will return a proper columns amount
- Changed configuration to static calls
- Removed absolute method getConnection from repository
- Added Heartbeat period and event support 

## v2.2.0 (2017-03-10)
- Removed foreign keys from events 

## v2.1.3 (2016-11-26)
- Documentation update
- BinLogSocketConnect exception set as const
- 'Dbname' removed from configuration as is deprecated
- MySQLRepository and BinLogSocketConnect extracted to interfaces
- Register slave use now hostname and port to be correct display in "SHOW SLAVE HOSTS"
- Added foreign keys info to events

## v2.1.2 (2016-11-26)
- Added json decoder 16/32 int support
    
## v2.1.1 (2016-11-19)
- Fix for json decode
- Table cache option moved to config
- Strict variables 

## v2.1.0 (2016-11-05)
- Basic implementation of json binary encoder for mysql 5.7
- Config now support ip and host setting
- Connection_id correctly decoded
- Events dispatcher now can work with 2.8 lib
- Some code cleanup
- Added new tests

## v2.0.2 (2016-08-29)
- Added MariaDB compatibility 
- Code cleanup

## v2.0.1 (2016-08-28)
- Added new field support TIMESTAMP=7
- Query event fix
- Added db charset to db connection

## v2.0.0 (2016-08-26)
- Added MariaDb support
- Added symphony event dispatcher 
- Added db charset to db connection
- Removed support for php 5.4
- Added slave register

## v1.0.3 (2016-07-16)
- Added MariaDb gitid support (backport from 2.0.0-pre)

## v1.0.2 (2016-05-05)
- Fixed handling not existing value in enum definitions

## v1.0.1 (2016-03-??)
- Fixed missing Config attr

## v1.0.0 (2016-05-05)
- Added php5.4 compatibility 
- Added new results set 
- Added benchmark results to readme
- Added travis for tests
