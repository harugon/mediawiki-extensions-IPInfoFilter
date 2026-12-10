<?php
/**
 * MaxMind から GeoLite2 データベースをダウンロードし、
 * $wgIPInfoFilterGeoLite2CountryPath / $wgIPInfoFilterGeoLite2AsnPath のファイルを置き換える。
 *
 * 使い方:
 *   php maintenance/run.php IPInfoFilter:UpdateGeoIPDatabase
 *
 * @file
 * @ingroup Maintenance
 */

namespace MediaWiki\Extension\IPInfoFilter\Maintenance;

use GeoIp2\Database\Reader;
use Maintenance;
use MediaWiki\MediaWikiServices;
use PharData;
use RecursiveIteratorIterator;
use Throwable;

// @codeCoverageIgnoreStart
$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";
// @codeCoverageIgnoreEnd

class UpdateGeoIPDatabase extends Maintenance {

	/**
	 * MaxMind の直接ダウンロード用 URL（%s はエディション名）
	 * @see https://dev.maxmind.com/geoip/updating-databases/
	 */
	private const DOWNLOAD_URL = 'https://download.maxmind.com/geoip/databases/%s/download?suffix=tar.gz';

	/** 保存先の設定名 => エディション名 */
	private const EDITIONS = [
		'IPInfoFilterGeoLite2CountryPath' => 'GeoLite2-Country',
		'IPInfoFilterGeoLite2AsnPath' => 'GeoLite2-ASN',
	];

	public function __construct() {
		parent::__construct();
		$this->addDescription(
			'Downloads the GeoLite2 databases from MaxMind and replaces the files set in ' .
			'$wgIPInfoFilterGeoLite2CountryPath and $wgIPInfoFilterGeoLite2AsnPath.'
		);
		$this->requireExtension( 'IPInfoFilter' );
	}

	public function execute() {
		$config = $this->getConfig();
		$accountId = (string)$config->get( 'IPInfoFilterMaxMindAccountId' );
		$licenseKey = (string)$config->get( 'IPInfoFilterMaxMindLicenseKey' );
		if ( $accountId === '' || $licenseKey === '' ) {
			$this->fatalError(
				'Set $wgIPInfoFilterMaxMindAccountId and $wgIPInfoFilterMaxMindLicenseKey in LocalSettings.php.'
			);
		}
		if ( !class_exists( PharData::class ) ) {
			$this->fatalError( 'The PHP phar extension is required to extract the downloaded archives.' );
		}

		$targets = [];
		foreach ( self::EDITIONS as $configName => $edition ) {
			$path = $config->get( $configName );
			if ( $path ) {
				$targets[$edition] = (string)$path;
			}
		}
		if ( !$targets ) {
			$this->fatalError(
				'Set $wgIPInfoFilterGeoLite2CountryPath and/or $wgIPInfoFilterGeoLite2AsnPath in LocalSettings.php.'
			);
		}

		$failed = false;
		foreach ( $targets as $edition => $path ) {
			$this->output( "Updating $edition ($path)...\n" );
			$error = $this->updateEdition( $edition, $path, $accountId, $licenseKey );
			if ( $error === null ) {
				$this->output( "  done.\n" );
			} else {
				$this->error( "  $error" );
				$failed = true;
			}
		}
		if ( $failed ) {
			$this->fatalError( 'Failed to update the GeoLite2 databases.' );
		}
		$this->output( "GeoLite2 databases updated successfully.\n" );
	}

	/**
	 * @param string $edition
	 * @param string $path 保存先のファイル
	 * @param string $accountId
	 * @param string $licenseKey
	 * @return string|null 失敗したときはエラーメッセージ
	 */
	private function updateEdition( string $edition, string $path, string $accountId, string $licenseKey ): ?string {
		$dir = dirname( $path );
		if ( !is_dir( $dir ) || !is_writable( $dir ) ) {
			return "The directory \"$dir\" does not exist or is not writable.";
		}

		$request = MediaWikiServices::getInstance()->getHttpRequestFactory()->create(
			sprintf( self::DOWNLOAD_URL, $edition ),
			[
				'username' => $accountId,
				'password' => $licenseKey,
				// ファイル本体は別のホスト（Cloudflare R2 の署名付き URL）にリダイレクトされる。
				// 別のホストへのリダイレクトでは、認証ヘッダーは送られない。
				'followRedirects' => true,
				'timeout' => 300,
			],
			__METHOD__
		);
		$status = $request->execute();
		if ( !$status->isOK() ) {
			// 失敗したときの HTTP ステータスコードは Status の値に入る（応答がないときは 0 か null）
			$code = (int)$status->getValue();
			if ( $code === 401 ) {
				return 'Authentication failed (HTTP 401). Check $wgIPInfoFilterMaxMindAccountId ' .
					'and $wgIPInfoFilterMaxMindLicenseKey.';
			}
			if ( $code === 0 ) {
				return 'Download failed: no response from download.maxmind.com. ' .
					'Check the network connection and $wgHTTPProxy.';
			}
			return "Download failed (HTTP $code).";
		}

		// 同じディレクトリに一時ファイルを作り、検証してから rename で置き換える。
		// 同じファイルシステム内の rename は不可分なので、読み込み中のリクエストが
		// 書きかけのファイルを開くことはない。
		$token = bin2hex( random_bytes( 8 ) );
		$archive = "$dir/.$edition-$token.tar.gz";
		$tmpDatabase = "$dir/.$edition-$token.mmdb";
		try {
			if ( file_put_contents( $archive, $request->getContent() ) === false ) {
				return "Could not write \"$archive\".";
			}
			if ( !$this->extractDatabase( $archive, $tmpDatabase ) ) {
				return 'The downloaded archive does not contain a .mmdb file.';
			}
			$reader = new Reader( $tmpDatabase );
			$type = $reader->metadata()->databaseType;
			$reader->close();
			if ( $type !== $edition ) {
				return "The downloaded database is \"$type\", not \"$edition\".";
			}
			if ( !rename( $tmpDatabase, $path ) ) {
				return "Could not replace \"$path\".";
			}
		} catch ( Throwable $e ) {
			return 'The downloaded database is invalid: ' . $e->getMessage();
		} finally {
			foreach ( [ $archive, $tmpDatabase ] as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		}
		return null;
	}

	/**
	 * アーカイブ（EDITION_YYYYMMDD/EDITION.mmdb などを含む tar.gz）から .mmdb を取り出す
	 *
	 * @param string $archive
	 * @param string $dest
	 * @return bool .mmdb が見つかり、コピーできたら true
	 */
	private function extractDatabase( string $archive, string $dest ): bool {
		$phar = new PharData( $archive );
		foreach ( new RecursiveIteratorIterator( $phar ) as $file ) {
			if ( substr( $file->getFilename(), -5 ) === '.mmdb' ) {
				return copy( $file->getPathname(), $dest );
			}
		}
		return false;
	}
}

// @codeCoverageIgnoreStart
$maintClass = UpdateGeoIPDatabase::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
