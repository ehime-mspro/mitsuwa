<?php

namespace App\Console\Commands\Concerns;

/**
 * 画面の案内に出す artisan コマンドの文字列を組み立てる（ops:mail-test と ops:backup-restore で共通）。
 *
 * さくらのレンタルサーバーで `php` とだけ打って動くのは、さくらが決めた既定の PHP。
 * 以前は既定が PHP 7.4 で、「Your Composer dependencies require a PHP version ">= 8.3.0"」のような
 * 英語のエラーで止まった（2026-12-18 の実測では既定も 8.3.37 になっていた）。既定はまた変わりうるので、
 * 画面の案内をそのまま打つ非エンジニアが迷わないよう、今このコマンドを動かしている
 * PHP の場所（PHP_BINARY。本番なら /usr/local/php/8.3/bin/php）から組み立てる。
 */
trait SuggestsArtisanCommands
{
    protected function artisanCommand(string $arguments): string
    {
        return PHP_BINARY.' artisan '.$arguments;
    }
}
