<?php

declare(strict_types=1);

namespace think\databackup\Tests;

use think\databackup\Restore;

/**
 * 语句拆分器纯单元测试：不依赖数据库，覆盖字符串/反引号/注释/分号转义等边界。
 */
final class SplitStatementsTest extends TestCase
{
    public function testSplitSimpleStatements(): void
    {
        $sql = "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n";
        $stmts = Restore::splitStatements($sql);

        self::assertCount(2, $stmts);
        self::assertSame('SET NAMES utf8mb4', $stmts[0]);
        self::assertSame('SET FOREIGN_KEY_CHECKS=0', $stmts[1]);
    }

    public function testSemicolonInsideStringIsNotSplit(): void
    {
        $sql = "INSERT INTO `t` (`name`) VALUES ('a;b;c');\nINSERT INTO `t` (`name`) VALUES ('x');\n";
        $stmts = Restore::splitStatements($sql);

        self::assertCount(2, $stmts);
        self::assertStringContainsString("'a;b;c'", $stmts[0]);
    }

    public function testEscapedQuoteInsideString(): void
    {
        $sql = "INSERT INTO `t` (`v`) VALUES ('it\\'s ok;');\n";
        $stmts = Restore::splitStatements($sql);

        self::assertCount(1, $stmts);
    }

    public function testDoubleQuoteString(): void
    {
        $sql = 'INSERT INTO `t` (`v`) VALUES ("hello; world");' . "\n";
        $stmts = Restore::splitStatements($sql);

        self::assertCount(1, $stmts);
    }

    public function testLineCommentIsDropped(): void
    {
        $sql = "-- 这是一条注释，里面有; 分号\nDROP TABLE IF EXISTS `t`;\n";
        $stmts = Restore::splitStatements($sql);

        self::assertCount(1, $stmts);
        self::assertStringContainsString('DROP TABLE', $stmts[0]);
    }

    public function testHashCommentIsDropped(): void
    {
        $sql = "# 注释里的; 分号\nCREATE TABLE `t` (`id` INT);\n";
        $stmts = Restore::splitStatements($sql);

        self::assertCount(1, $stmts);
    }

    public function testBlockCommentIsDropped(): void
    {
        $sql = "/* 块注释; 分号 */\nCREATE TABLE `t` (`id` INT);\n";
        $stmts = Restore::splitStatements($sql);

        self::assertCount(1, $stmts);
    }

    public function testBacktickIdentifierWithSpecialChars(): void
    {
        $sql = "CREATE TABLE `my-table;x` (`id` INT);\n";
        $stmts = Restore::splitStatements($sql);

        self::assertCount(1, $stmts);
    }
}
