// The words the import from WordPress writes into the site (docs/design/admin-english.md §28): kept in
// the drafts, the theme's parts, rules.json and types.json, where the site's visitors and its own
// screens read them. They are in Japanese whatever the language of the admin's screen is (the site's
// language is not the screen's), so they are here and not in words/: what a screen says goes there.
// Each is used where the old site gave no words of its own.

// ------------------------------------------------------------ Contact Form 7 (cf7-core.mjs)

/** The button of a form whose own has no words, or that has no button. */
export const SUBMIT_LABEL = '送信';
/** A rule's subject when nothing of Contact Form 7's is left; $title cut by the caller (9 characters are the words'). */
export const formSubject = (title) => `フォーム「${title}」の送信`;
/** A form's rule's name; $title cut by the caller (3 characters are the words'). */
export const noticeRuleLabel = (title) => `${title}の通知`;

// ------------------------------------------------------------ a classic theme (classic-theme-core.mjs): the sources of its parts and layouts

/** A menu's name read aloud when the theme gives it none, in the header and in the footer. */
export const HEADER_MENU_LABEL = 'メインメニュー';
export const FOOTER_MENU_LABEL = 'フッターのメニュー';
/** The link past the header, when the theme has none. */
export const SKIP_LABEL = '本文へ移動';
/** The sidebar's name (its part's, and read aloud), when neither the theme nor its widgets' area has one. */
export const SIDEBAR_LABEL = 'サイドバー';
/** The comment at the head of each source made ($date: "2026-12-11", or ''), and before each placeholder photo: the picture's address. */
export const madeFrom = (date) => ` WordPress のテーマ（従来型）から変換（試験提供）${date === '' ? '' : `・${date}`} `;
export const pictureFrom = (address) => ` WordPress の画像: ${address} `;
export const NO_ADDRESS = '（アドレスなし）';

// ------------------------------------------------------------ ACF (acf-core.mjs): types.json, and its data

/** A data type's fields made of what every post has, and of its taxonomy when that has no name. */
export const FIELD_LABELS = { title: 'タイトル', body: '本文', image: 'アイキャッチ画像', terms: '分類' };
/** A field's label, and a data type's, when the export gives none that can be used. */
export const NO_FIELD_LABEL = '項目';
export const NO_TYPE_LABEL = 'データ';
/** The two values of a yes/no field when ACF has no words of its own for them. */
export const YES_NO = ['はい', 'いいえ'];

// Not written, but looked for: the words of a Japanese site's own names that say they hold people's
// details (acf-core.mjs personalMarks; the Latin ones are there).

/** In a post type's name: an order, a member, an inquiry. */
export const PERSONAL_NAMES_JA = ['注文', '受注', '会員', '顧客', '購入', '決済', '請求', '予約', '応募', '申込', '申し込み', '問い合わせ', '問合せ', '寄付', '患者', '名簿'];
/** In a field's name or label: an e-mail address, a phone number, an address. */
export const PERSONAL_FIELDS_JA = { email: ['メール'], tel: ['電話', '携帯', 'ファックス', 'FAX'], address: ['住所', '郵便番号', '所在地'] };
