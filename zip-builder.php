<?php
/**
 * 日本郵便の郵便番号データ（CSV）から、先頭 3 桁ごとの JSON を作る。
 *
 * WordPress に頼らない（素の PHP で動く）。同じファイルを 2 か所で使う:
 *   - 弊社の共通の場所（GitHub の sealast/zip-data。月に 1 回 `php build.php` が呼ぶ）
 *   - サイトの中に持つ形（このテーマの inc/zip.php が、WP-Cron で呼ぶ）
 * 直すときは、テーマの側（wp-template）を直し、sealast/zip-data の同じ名前のファイルへ写す。
 *
 * 元のデータ: 日本郵便「住所の郵便番号（1 レコード 1 行、UTF-8 形式）」utf_ken_all.csv
 *   列: 0 団体コード / 1 旧郵便番号 / 2 郵便番号（7 桁） / 3〜5 読み / 6 都道府県 / 7 市区町村 / 8 町域 / 9〜 区分
 * 書き出す形: <先頭 3 桁>.json = { "3710022": [ [ "群馬県", "前橋市", "千代田町" ] ], ... }
 *   1 つの郵便番号に住所が複数あるときは、配列に複数入る。
 *
 * @package original-theme
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- WordPress の外（GitHub Actions）でも動かすので、素の PHP の関数を使う
// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- 失敗は戻り値で確かめている

if ( class_exists( 'Wp_Stack_Zip_Builder', false ) ) {
	return;
}

/**
 * 郵便番号データの作成。
 */
final class Wp_Stack_Zip_Builder {

	/** データの形の版。形を変えるときは上げ、置き場所を /v2/ にする */
	public const FORMAT_VERSION = 1;

	/** これより少ない件数のデータは、壊れているとみなして使わない（2026-11 時点で約 12 万 4 千件） */
	public const MIN_ROWS = 110000;

	/** 前回より、この割合を超えて減っていたら使わない */
	public const MAX_SHRINK = 0.02;

	/** 日本郵便のダウンロードページ。場所が移っても転送されるので、zip の URL は固定で持たず、このページのリンクから読み取る */
	public const DOWNLOAD_PAGE = 'https://www.post.japanpost.jp/zipcode/dl/utf-zip.html';

	/** 全国分の zip のファイル名 */
	public const ZIP_NAME = 'utf_ken_all.zip';

	/**
	 * ダウンロードページの HTML から、全国分の zip の URL を読み取る。見つからなければ null。
	 *
	 * @param string $html     ダウンロードページの HTML。
	 * @param string $page_url そのページの URL（転送されたあとの、最後の URL）。
	 */
	public static function find_zip_url( string $html, string $page_url ): ?string {
		if ( 1 !== preg_match( '/href="([^"]*' . preg_quote( self::ZIP_NAME, '/' ) . ')"/', $html, $m ) ) {
			return null;
		}
		$url = self::resolve_url( $page_url, html_entity_decode( $m[1] ) );
		// 日本郵便のサイトの外は取りに行かない
		return 1 === preg_match( '#^https://[a-z0-9.-]+\.japanpost\.jp/#', $url ) ? $url : null;
	}

	/**
	 * 相対の URL を、元の URL を基準にして絶対の URL にする。
	 */
	public static function resolve_url( string $base, string $relative ): string {
		if ( 1 === preg_match( '#^https?://#', $relative ) ) {
			return $relative;
		}
		$parts  = parse_url( $base );
		$origin = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );
		if ( str_starts_with( $relative, '/' ) ) {
			return $origin . $relative;
		}
		return $origin . preg_replace( '#/[^/]*$#', '/', $parts['path'] ?? '/' ) . $relative;
	}

	/**
	 * CSV から JSON を作り、$out_dir に書き出す。
	 *
	 * 先に一時フォルダへ全部書き、確かめてから入れ替える。確かめに落ちたときは、$out_dir を触らない。
	 *
	 * @param string $csv_path utf_ken_all.csv のパス。
	 * @param string $out_dir  書き出し先（.../v1）。
	 * @return array{ok:bool,message:string,rows:int,zipcodes:int,files:int}
	 */
	public static function build( string $csv_path, string $out_dir ): array {
		$result = [
			'ok'       => false,
			'message'  => '',
			'rows'     => 0,
			'zipcodes' => 0,
			'files'    => 0,
		];

		$in = @fopen( $csv_path, 'rb' );
		if ( false === $in ) {
			$result['message'] = 'CSV を開けません';
			return $result;
		}

		$out_dir = rtrim( $out_dir, '/\\' );
		$tmp_dir = $out_dir . '.tmp-' . getmypid();
		self::remove_dir( $tmp_dir );
		if ( ! @mkdir( $tmp_dir, 0755, true ) ) {
			fclose( $in );
			$result['message'] = '一時フォルダを作れません';
			return $result;
		}

		// メモリを使いすぎないよう、先頭 3 桁ごとの途中ファイルへ少しずつ書き足す
		$buffer   = [];
		$buffered = 0;
		$rows     = 0;
		$bad      = 0;
		while ( false !== ( $row = fgetcsv( $in, 0, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			if ( count( $row ) < 9 || 1 !== preg_match( '/^[0-9]{7}$/', (string) $row[2] ) ) {
				++$bad;
				continue;
			}
			$zip  = (string) $row[2];
			$line = $zip . "\t" . trim( (string) $row[6] ) . "\t" . trim( (string) $row[7] ) . "\t" . self::clean_town( (string) $row[8] ) . "\n";

			$buffer[ substr( $zip, 0, 3 ) ][] = $line;
			++$rows;
			if ( ++$buffered >= 5000 ) {
				self::flush( $buffer, $tmp_dir );
				$buffer   = [];
				$buffered = 0;
			}
		}
		fclose( $in );
		self::flush( $buffer, $tmp_dir );
		$result['rows'] = $rows;

		// 確かめ 1: 件数と、読めなかった行の割合
		if ( $rows < self::MIN_ROWS ) {
			self::remove_dir( $tmp_dir );
			$result['message'] = "件数が少なすぎます（{$rows} 件）。データの形が変わったか、取得に失敗しています";
			return $result;
		}
		if ( $bad > $rows * 0.001 ) {
			self::remove_dir( $tmp_dir );
			$result['message'] = "読めない行が多すぎます（{$bad} 行）。データの形が変わった可能性があります";
			return $result;
		}

		// 確かめ 2: 前回より大きく減っていないか
		$previous = self::read_meta( $out_dir );
		if ( null !== $previous && $rows < $previous['rows'] * ( 1 - self::MAX_SHRINK ) ) {
			self::remove_dir( $tmp_dir );
			$result['message'] = "前回（{$previous['rows']} 件）より大きく減っています（{$rows} 件）";
			return $result;
		}

		// 途中ファイルを JSON にする
		$zipcodes = 0;
		$files    = 0;
		foreach ( (array) glob( $tmp_dir . '/*.tsv' ) as $tsv ) {
			$data = [];
			foreach ( (array) file( (string) $tsv, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
				[ $zip, $pref, $city, $town ] = explode( "\t", (string) $line ) + [ '', '', '', '' ];
				$entry                        = [ $pref, $city, $town ];
				if ( ! in_array( $entry, $data[ $zip ] ?? [], true ) ) {
					$data[ $zip ][] = $entry;
				}
			}
			ksort( $data, SORT_STRING );
			$zipcodes += count( $data );
			$json      = json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( false === $json || false === file_put_contents( $tmp_dir . '/' . basename( (string) $tsv, '.tsv' ) . '.json', $json ) ) {
				self::remove_dir( $tmp_dir );
				$result['message'] = 'JSON を書けません';
				return $result;
			}
			unlink( (string) $tsv );
			++$files;
		}

		$meta = [
			'format'   => self::FORMAT_VERSION,
			'built_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'rows'     => $rows,
			'zipcodes' => $zipcodes,
			'files'    => $files,
			'source'   => '日本郵便 郵便番号データ（住所の郵便番号・1 レコード 1 行・UTF-8 形式）',
		];
		file_put_contents( $tmp_dir . '/meta.json', (string) json_encode( $meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) . "\n" );

		// 入れ替える（古いほうを横へよけてから、新しいほうを置く）
		$old_dir = $out_dir . '.old-' . getmypid();
		self::remove_dir( $old_dir );
		if ( is_dir( $out_dir ) && ! @rename( $out_dir, $old_dir ) ) {
			self::remove_dir( $tmp_dir );
			$result['message'] = '古いデータをよけられません';
			return $result;
		}
		if ( ! @rename( $tmp_dir, $out_dir ) ) {
			if ( is_dir( $old_dir ) ) {
				@rename( $old_dir, $out_dir );
			}
			self::remove_dir( $tmp_dir );
			$result['message'] = '新しいデータを置けません';
			return $result;
		}
		self::remove_dir( $old_dir );

		$result['ok']       = true;
		$result['zipcodes'] = $zipcodes;
		$result['files']    = $files;
		$result['message']  = "{$rows} 件（郵便番号 {$zipcodes} 個、{$files} ファイル）を書き出しました";
		return $result;
	}

	/**
	 * 町域の欄から、住所としてそのまま使えない書き方を取り除く。
	 *
	 * 例: 「以下に掲載がない場合」→ 空 / 「大通西（１〜１９丁目）」→「大通西」/ 「○○の次に番地がくる場合」→ 空 / 「○○一円」→ 空
	 */
	public static function clean_town( string $town ): string {
		$town = trim( $town );
		if ( '以下に掲載がない場合' === $town || str_contains( $town, 'の次に番地がくる場合' ) ) {
			return '';
		}
		// 「一円」という名前の町（滋賀県多賀町一円）はそのまま。「○○一円」は市区町村の全域の意味なので空にする
		if ( '一円' !== $town && str_ends_with( $town, '一円' ) ) {
			return '';
		}
		// かっこの中は補足（丁目の範囲、「その他」、階数など）なので取る
		$cut = mb_strpos( $town, '（' );
		if ( false !== $cut ) {
			$town = mb_substr( $town, 0, $cut );
		}
		// 「、」で並べた書き方（複数の地名を 1 行にまとめたもの）は、特定できないので空にする
		if ( str_contains( $town, '、' ) ) {
			return '';
		}
		return trim( $town );
	}

	/**
	 * 前回の meta.json を読む。無ければ null。
	 *
	 * @return array{rows:int}|null
	 */
	public static function read_meta( string $out_dir ): ?array {
		$path = rtrim( $out_dir, '/\\' ) . '/meta.json';
		if ( ! is_readable( $path ) ) {
			return null;
		}
		$meta = json_decode( (string) file_get_contents( $path ), true );
		if ( ! is_array( $meta ) || empty( $meta['rows'] ) ) {
			return null;
		}
		$meta['rows'] = (int) $meta['rows'];
		return $meta;
	}

	/**
	 * たまった行を、先頭 3 桁ごとの途中ファイルへ書き足す。
	 *
	 * @param array<string,list<string>> $buffer  先頭 3 桁 => 行。
	 * @param string                     $tmp_dir 一時フォルダ。
	 */
	private static function flush( array $buffer, string $tmp_dir ): void {
		foreach ( $buffer as $prefix => $lines ) {
			file_put_contents( $tmp_dir . '/' . $prefix . '.tsv', implode( '', $lines ), FILE_APPEND );
		}
	}

	/**
	 * フォルダを中身ごと消す（この処理が作った一時フォルダだけに使う）。
	 */
	private static function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			if ( is_file( (string) $file ) ) {
				unlink( (string) $file );
			}
		}
		@rmdir( $dir );
	}
}
