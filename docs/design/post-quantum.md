# 耐量子暗号への対応

- 状態: 2026-12-31。自動更新の署名を ML-DSA-87 に替え、外部ログインとパスキーで ES384・ML-DSA を受けられるようにした。本番の ML-DSA-87 の鍵は同じ日に持ち主が作り、公開鍵を登録した（updates.md §10）
- 実装: `packages/server/MlDsa.php`（検証の入口）、`packages/pqcrypto-compat/`（同梱の純 PHP の検証器）、`tools/mldsa-key.php` と `tools/pqcrypto-compat/`（署名する側。リリースの道具と試験だけが使い、一式には入れない）、`Updates.php`・`ExternalLogin.php`・`Passkeys.php`

## 1. なぜ替えるか

- NSA・CISA・NIST などの共同声明（2026-12、[USG Follow-Up Joint Statement on Post-Quantum Cryptography](https://www.nsa.gov/Press-Room/Press-Releases-Statements/Press-Release-View/Article/4687735/usg-follow-up-joint-statement-on-post-quantum-cryptography/)）は、P-384・P-521 のほかの楕円曲線（P-256・Ed25519・X25519 など）を、急いで耐量子暗号に移すものに挙げた
- NIST の移行の表（[Cryptographic Algorithm Transitions](https://csrc.nist.gov/projects/crypto-transitions)、2026-12-30 更新）：

| 方式 | 今 | 2027-12-31 の後 | 2028-12-31 の後 | 2032-12-31 の後 |
|---|---|---|---|---|
| 384 ビット未満の曲線（P-256・Ed25519・X25519） | 非推奨 | 不可（すでに署名・保護されたものの検証などを除く） | 不可 | 不可 |
| RSA、P-384 以上の曲線 | 可 | 可 | 非推奨 | 不可（予定） |
| ML-DSA（FIPS 204）・ML-KEM（FIPS 203）・SLH-DSA（FIPS 205） | 可 | 可 | 可 | 可 |

- この製品で一番先に替えるのは自動更新の署名。破られると、全部のサイトに偽の本体を配れる

## 2. この製品で使っている暗号

公開鍵の暗号（量子計算機で破られうるもの）：

| 場所 | 方式 | 用途 | 耐量子か | 残す理由と期限 |
|---|---|---|---|---|
| `Updates.php` | ML-DSA-87 | 更新の目録の署名の検証 | はい | — |
| `tools/build-update.php` | Ed25519（ML-DSA-87 と並べて） | 0.10.0 までの版のサイトに渡す署名 | いいえ | 0.10.0 までの版はこれしか確かめられない。遅くとも 2027-12-31 まで（updates.md §10）。今の版は信じない |
| `ExternalLogin.php` | ES256（既定）・RS256・ES384・ML-DSA-87 | 外部ログインの ID トークンの検証 | ML-DSA-87 だけ | 方式は発行元が決め、`idTokenAlg` で 1 つに固定する。発行元が ML-DSA-87 で署名できるようになったら設定を替える。既定は、今ある設定の意味を変えないため ES256 のまま |
| `Passkeys.php` | ML-DSA-87・-65・-44、ES384、RS256、ES256（この順に求める） | パスキーの署名の検証 | ML-DSA だけ | ML-DSA を作れない端末のために残す。登録済みのものも使い続けられる。方式は端末が決めるので、期限は決めていない |
| `Updates.php`・`ExternalLogin.php` の取得、`Smtp.php`、MySQL への TLS | サーバーの OpenSSL・cURL の既定 | 外への TLS | サーバーしだい | この製品は曲線も鍵交換も指定しない。双方が ML-KEM に対応すれば（OpenSSL は 3.5 から）自動で使われる。更新の中身は TLS に頼らず、ML-DSA-87 の署名で守る |
| 前に置く Web サーバー | サーバーの設定 | 編集画面と公開サイトの TLS | サーバーしだい | §4 |

対称の暗号とハッシュ（今回の移行の対象外）：HMAC-SHA-256（前段との署名、切符、パスキーの challenge、プラグインの画面、照合の結果）、TOTP（RFC 6238 の HMAC-SHA-1）、パスワードのハッシュ（PHP の `PASSWORD_DEFAULT`）、SHA-256（一覧・トークン・PKCE）、XChaCha20-Poly1305（WordPress の移行用プラグインの一時ファイル）。

## 3. ML-DSA の検証器

**選んだもの**：[paragonie/pqcrypto_compat](https://github.com/paragonie/pqcrypto_compat) v0.4.2（ISC、コミット `ce792d662e3eed0f45c6561baba1b019410a858c`）のうち、ML-DSA の検証に要る 20 ファイルと LICENSE を、手を加えずに `packages/pqcrypto-compat/` に入れた（254KB）。各ファイルの SHA-256 は `test-ml-dsa.php` にあり、1 バイトでも違えば試験が落ちる。

- **自前で書かなかった理由**：検証に要るファイルがほかの部分（ML-KEM・X-Wing・sodium_compat）に頼らずに閉じていて、一部だけを入れられた。速さも足りた（下）。同じ計算を書き直すと、読む人と間違える所が増えるだけになる
- **サーバーの OpenSSL を使わない理由**：ML-DSA は OpenSSL 3.5 から。サーバーの版で道が分かれると、確かめるものが 2 つになる。どのサーバーでも同じ 1 つの実装だけを通す
- **監査**：作者は「独立の監査は受けていない」と書いている（README）。代わりに、下の試験で答えを確かめた。検証は公開の値（公開鍵・署名・本文）だけを扱うので、時間の差から漏れる秘密は無い。署名する側（`tools/`）は持ち主の PC でだけ動く
- `MlDsa::verify($set, $key, $message, $signature)`：組（44・65・87）は呼ぶ側が決める。鍵と署名の長さを先に見て、違えば読み込みもせずに `false`。形の壊れた署名の例外も `false`。文脈（context）はいつも空（RFC 9964・WebAuthn と同じ）

**試験**（`packages/server/test-ml-dsa.php`、CI の PHP 8.3・8.4・8.5）：

| 何と比べるか | 中身 |
|---|---|
| Wycheproof（C2SP、Apache-2.0） | 全件は 44 が 180、65 が 210、87 が 241（正しい 227 件、断るべき 404 件）。**2026-12-31 に PHP 8.3.37 と 8.5.12 で全件を流し、答えの違いは 0**。リポジトリには選んだ 121 件（384KB）を入れた。全件は元のファイルで数 MB あるので、`WGE_WYCHEPROOF=<mldsa_*_verify_test.json のあるフォルダ>` で流す |
| OpenSSL 3.5（Node.js から） | 3 つの組の鍵と署名（`fixtures/ml-dsa-openssl.json`）。同じシードから同じ公開鍵になることも |
| `openssl` コマンド（3.5 以上があるときだけ） | 互いの署名を互いに検証する |
| RFC 9964 付録 A | ML-DSA-87 の JWK と JWS |
| その場で作った鍵 | 1 ビット変えた署名・鍵・本文、長さ違い、別の鍵、別の組、文脈つきの署名はどれも通らない |

**速さ**（手元の PC の Docker、JIT なし。ML-DSA-87 の正しい署名 1 回）：

| | PHP 8.3 | PHP 8.5 |
|---|---|---|
| 最初の 1 回（ファイルの読み込みを含む） | 104 ミリ秒 | 58 ミリ秒 |
| 2 回目から（中央値） | 13 ミリ秒 | 11 ミリ秒 |

増えるメモリは約 2.9MB。検証するのは、更新の確認（1 日 1 回）、照合のときの残した版ごと、ログインのたびに 1 回ずつなので、この速さで足りる。

## 4. 前に置く Web サーバー

編集画面・公開サイトの TLS は、前に置く Web サーバー（レンタルサーバー、Caddy、nginx など）のもので、この製品は関わらない。自分で前に置いているとき：

- **鍵交換**：Caddy は `x25519mlkem768`（ML-KEM と X25519 の組み合わせ）に対応し、`curves` は変えないことを勧めている（[Caddy の `tls`](https://caddyserver.com/docs/caddyfile/directives/tls)）。`curves` を自分で絞っていて `x25519mlkem768` が無い設定では、耐量子の鍵交換にならない
- **証明書の鍵**：Caddy で選べるのは ed25519・p256・p384・rsa2048・rsa4096 で、耐量子のものはまだ無い（[`key_type`](https://caddyserver.com/docs/caddyfile/options)、2026-12-31 に確認）。つなぎとして P-384 にできる（全体の設定）：

```
{
	key_type p384
}
```

## 5. 前の版（0.10.0）と行き来しても壊れないこと

0.10.0 のコードを実際に動かして確かめる（取り出し方と、更新の試験の中身は updates.md §10.1）。`test-older-logins.php` が見るもの：

- **発行元の鍵の一覧（JWKS）に知らない鍵が混ざる**：ML-DSA-87（`kty: AKP`）・ES384・どの版も知らない種類の鍵が、ES256 の鍵の前に並んでいても、0.10.0 も今の版も ES256 のトークンでログインできる（`kid` があっても無くても）。ML-DSA-87 で署名したトークンは、方式を ES256 に設定したサイトではどちらの版も断る
- **パスキーの表**：0.10.0 で登録したパスキーは今の版で使える。今の版で登録した ML-DSA・ES384 のパスキーは、0.10.0 に戻すと断られる（誤りにはならない）。ほかのパスキーと新しい登録は 0.10.0 で動き、もう一度今の版にすると全部使える（passkey.md §4）

## 6. 残っていること

- 本番の ML-DSA-87 の鍵の組は、2026-12-31 に持ち主が作って登録した（updates.md §10）
- Ed25519 の署名をいつやめるか（持ち主。同じ節）
- 実機の端末が作る ML-DSA のパスキー（試したのは試験の中の認証器だけ）
- 本物の発行元の ML-DSA-87 の ID トークン（試験の中の発行元だけ）
