<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Komplettsicherung\Tests\Unit\Ziel;

use OCA\Komplettsicherung\Ziel\S3Signatur;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Prüfwerte von AWS: die vier Beispiele aus „Authenticating Requests: Using the Authorization Header (AWS Signature Version 4)“
 * im S3-Handbuch und Fälle aus der veröffentlichten „AWS Signature Version 4 Test Suite“. Die Zugangsdaten sind die
 * Beispielwerte aus den Dokumenten.
 */
class S3SignaturTest extends TestCase {
	private const LEER = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	/** @return array<string, array{string, string, array<string, string>, array<string, string>, string, string}> */
	public static function s3Beispiele(): array {
		$host = ['Host' => 'examplebucket.s3.amazonaws.com'];
		$put = hash('sha256', 'Welcome to Amazon S3.');
		return [
			'GET Object' => ['GET', '/test.txt', [], $host + ['Range' => 'bytes=0-9', 'x-amz-content-sha256' => self::LEER], self::LEER,
				'f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41'],
			'PUT Object' => ['PUT', '/test$file.text', [], $host + ['Date' => 'Fri, 24 May 2013 00:00:00 GMT', 'x-amz-storage-class' => 'REDUCED_REDUNDANCY', 'x-amz-content-sha256' => $put], $put,
				'98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd'],
			'GET Bucket Lifecycle' => ['GET', '/', ['lifecycle' => ''], $host + ['x-amz-content-sha256' => self::LEER], self::LEER,
				'fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543'],
			'List Objects' => ['GET', '/', ['prefix' => 'J', 'max-keys' => '2'], $host + ['x-amz-content-sha256' => self::LEER], self::LEER,
				'34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7'],
		];
	}

	/**
	 * @param array<string, string> $abfrage
	 * @param array<string, string> $kopf
	 */
	#[DataProvider('s3Beispiele')]
	public function testBeispieleAusDemS3Handbuch(string $methode, string $pfad, array $abfrage, array $kopf, string $pruefsumme, string $erwartet): void {
		$signatur = new S3Signatur('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1');
		$aus = $signatur->kopf($methode, S3Signatur::pfad($pfad), $abfrage, $kopf, $pruefsumme, gmmktime(0, 0, 0, 5, 24, 2013));
		self::assertSame('20130524T000000Z', $aus['x-amz-date']);
		self::assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, SignedHeaders=', $aus['Authorization']);
		self::assertStringEndsWith('Signature=' . $erwartet, $aus['Authorization']);
	}

	/** @return array<string, array{string, array<string, string>, array<string, string>, string}> */
	public static function pruefreihe(): array {
		return [
			'get-vanilla' => ['GET', [], [], '5fa00fa31553b73ebf1942676e86291e8372ff2a2260956d9b8aae1d763fbf31'],
			'get-vanilla-query-order-key-case' => ['GET', ['Param2' => 'value2', 'Param1' => 'value1'], [], 'b97d918cfa904a5beff61c982a1b6f458b799221646efd99d3219ec94cdf2500'],
			'post-vanilla' => ['POST', [], [], '5da7c1a2acd57cee7505fc6676e4e544621c30862966e37dddb68e92efbe5d6b'],
			'post-header-key-sort' => ['POST', [], ['My-Header1' => 'value1'], 'c5410059b04c1ee005303aed430f6e6645f61f4dc9e1461ec8f8916fdf18852c'],
		];
	}

	/**
	 * @param array<string, string> $abfrage
	 * @param array<string, string> $kopf
	 */
	#[DataProvider('pruefreihe')]
	public function testVeroeffentlichteTestreihe(string $methode, array $abfrage, array $kopf, string $erwartet): void {
		$signatur = new S3Signatur('AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', 'us-east-1', 'service');
		$aus = $signatur->kopf($methode, '/', $abfrage, ['Host' => 'example.amazonaws.com'] + $kopf, self::LEER, gmmktime(12, 36, 0, 8, 30, 2015));
		self::assertStringEndsWith('Signature=' . $erwartet, $aus['Authorization']);
	}

	public function testPfadUndAbfrageWerdenNachDenRegelnKodiert(): void {
		self::assertSame('/a%20b/%C3%BC~x/%2B', S3Signatur::pfad('/a b/ü~x/+'));
		self::assertSame('a=%2F&b=%20', S3Signatur::abfrage(['b' => ' ', 'a' => '/']));
	}
}
