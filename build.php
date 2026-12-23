<?php
/**
 * 日本郵便の郵便番号データを取ってきて、site/v1/ に先頭 3 桁ごとの JSON を作る。
 *
 * 使い方: php build.php            （日本郵便から取ってくる）
 *         php build.php <CSV のパス>（手元の CSV から作る。試すとき用）
 *
 * 作る処理の本体は zip-builder.php。
 * 確かめに落ちたとき（件数が少ない、前回より大きく減った、形が変わった）は、site/v1/ を触らずに終了コード 1 で終わる。
 */

declare( strict_types=1 );

require __DIR__ . '/zip-builder.php';

const USER_AGENT = 'zip-data-builder (+https://zip.sealast.jp/)';

function fail( string $message ): never {
	fwrite( STDERR, "失敗: {$message}\n" );
	exit( 1 );
}

/**
 * URL を取ってくる。転送をたどり、最後の URL も返す。
 *
 * @return array{body:string,url:string}
 */
function fetch( string $url ): array {
	$context = stream_context_create(
		[
			'http' => [
				'user_agent'      => USER_AGENT,
				'follow_location' => 1,
				'max_redirects'   => 5,
				'timeout'         => 120,
			],
		]
	);
	$body = @file_get_contents( $url, false, $context );
	if ( false === $body ) {
		fail( "取得できません: {$url}" );
	}
	// 転送されたときは、応答のヘッダーの Location をたどって最後の URL を求める
	$final = $url;
	foreach ( $http_response_header ?? [] as $header ) {
		if ( 1 === preg_match( '/^Location:\s*(\S+)/i', $header, $m ) ) {
			$final = Wp_Stack_Zip_Builder::resolve_url( $final, $m[1] );
		}
	}
	return [
		'body' => $body,
		'url'  => $final,
	];
}

$work = sys_get_temp_dir() . '/zip-data-' . getmypid();
@mkdir( $work, 0700, true );

if ( isset( $argv[1] ) ) {
	$csv = $argv[1];
} else {
	$page    = fetch( Wp_Stack_Zip_Builder::DOWNLOAD_PAGE );
	$zip_url = Wp_Stack_Zip_Builder::find_zip_url( $page['body'], $page['url'] );
	if ( null === $zip_url ) {
		fail( 'ダウンロードページに ' . Wp_Stack_Zip_Builder::ZIP_NAME . ' へのリンクが見つかりません（ページの作りが変わった可能性があります）' );
	}
	echo "取得: {$zip_url}\n";

	$zip_path = $work . '/' . Wp_Stack_Zip_Builder::ZIP_NAME;
	file_put_contents( $zip_path, fetch( $zip_url )['body'] );
	if ( 'PK' !== (string) file_get_contents( $zip_path, false, null, 0, 2 ) ) {
		fail( '取得したものが zip ではありません' );
	}

	if ( class_exists( 'ZipArchive' ) ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) || ! $zip->extractTo( $work ) ) {
			fail( 'zip を開けません' );
		}
		$zip->close();
	} else {
		// PHP に zip の拡張が無いときは、unzip コマンドを使う
		exec( 'unzip -o -q ' . escapeshellarg( $zip_path ) . ' -d ' . escapeshellarg( $work ), $out, $code );
		if ( 0 !== $code ) {
			fail( 'zip を開けません（unzip コマンド）' );
		}
	}
	$found = glob( $work . '/*.[cC][sS][vV]' );
	if ( ! $found ) {
		fail( 'zip の中に CSV がありません' );
	}
	$csv = $found[0];
}

$result = Wp_Stack_Zip_Builder::build( $csv, __DIR__ . '/site/v1' );

foreach ( (array) glob( $work . '/*' ) as $file ) {
	@unlink( (string) $file );
}
@rmdir( $work );

if ( ! $result['ok'] ) {
	fail( $result['message'] );
}
echo $result['message'], "\n";
