<?php
/**
 * Language-aware tokenizer.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Lowercase, strip, stop-words per language, light stemming (Porter-ish for en, suffix stripping for others).
 */
class Tokenizer {

	/**
	 * Extra stop-words (from settings).
	 *
	 * @var string[]
	 */
	private $extra;

	/**
	 * Constructor.
	 *
	 * @param string[] $extra Extra stop-words.
	 */
	public function __construct( array $extra = array() ) {
		$this->extra = array_map( 'strtolower', $extra );
	}

	/**
	 * Stop-word list for a language.
	 *
	 * @param string $lang 2-letter code.
	 * @return array<string,true>
	 */
	public static function stopwords( string $lang ): array {
		static $cache = array();
		if ( isset( $cache[ $lang ] ) ) {
			return $cache[ $lang ];
		}
		$lists          = array(
			'en' => 'a an and are as at be but by for from has have he her his how i if in into is it its just more most no not of on or our so some than that the their them then there these they this to too very was we were what when where which who why will with you your about after again all also am any because been before being can could did do does doing down during each few further get got had having here how im ive make many may might much must my myself now off once only other ought over own same she should since still such those through under until up us use used using while would yours',
			'de' => 'aber alle als also am an auch auf aus bei bin bis bist da dadurch daher darum das dass dein deine dem den der des dessen deshalb die dies dieser dieses doch dort du durch ein eine einem einen einer eines er es euer eure für hatte hatten hattest hattet hier hinter ich ihr ihre im in ist ja jede jedem jeden jeder jedes jener jenes jetzt kann kannst können könnt machen mein meine mit muß mußt musst müssen müßt nach nachdem nein nicht nun oder seid sein seine sich sie sind soll sollen sollst sollt sonst soweit sowie und unser unsere unter vom von vor wann warum was weiter weitere wenn wer werde werden werdet weshalb wie wieder wieso wir wird wirst wo woher wohin zu zum zur über',
			'fr' => 'a ai aie ainsi alors au aucun aussi autre aux avant avec avoir bon car ce cela ces cet cette ceux chaque ci comme comment dans de des du donc dos droite début elle elles en encore est et eu fait faites fois font hors ici il ils je juste la le les leur là ma maintenant mais mes mien moins mon mot même ni nommés notre nous ou où par parce pas peut peu plupart pour pourquoi quand que quel quelle quelles quels qui sa sans ses seulement si sien son sont sous soyez sujet sur ta tandis tellement tels tes ton tous tout trop très tu voient vont votre vous vu ça étaient état étions été être',
			'es' => 'a al algo algunas algunos ante antes como con contra cual cuando de del desde donde durante e el ella ellas ellos en entre era erais eran eras eres es esa esas ese eso esos esta estaba estado estamos estan estar estas este esto estos estoy fue fueron fui fuimos ha habeis habia han has hasta hay la las le les lo los mas me mi mia mias mio mios mis mucho muchos muy nada ni no nos nosotras nosotros nuestra nuestras nuestro nuestros o os otra otras otro otros para pero poco por porque que quien quienes se sea sean ser si sido siendo sin sobre sois somos son soy su sus suya suyas suyo suyos tambien tanto te teneis tenemos tener tengo ti tiene tienen todo todos tu tus tuya tuyas tuyo tuyos un una uno unos vosotras vosotros vuestra vuestras vuestro vuestros y ya yo',
			'it' => 'a ad agli ai al alla alle allo anche avere aveva avevano ben che chi ci col come con cosa cui da dal dalla dalle dallo dei del della delle dello di dove e ed essere fa fare fra gli ha hanno ho i il in io la le lei li lo loro lui ma me mi mia mie miei mio ne negli nei nel nella nelle nello noi non nostra nostre nostri nostro o per perché più quale quando quanto quella quelle quelli quello questa queste questi questo qui se sei si sia siamo siete sono sopra sotto sta stati stato su sua sue sui sul sulla sulle sullo suo suoi ti tra tu tua tue tuo tuoi tutti tutto un una uno vi voi vostra vostre vostri vostro',
			'nl' => 'aan al alles als altijd andere ben bij daar dan dat de der deze die dit doch doen door dus een eens en er ge geen geweest haar had heb hebben heeft hem het hier hij hoe hun iemand iets ik in is ja je kan kon kunnen maar me meer men met mij mijn moet na naar niet niets nog nu of om omdat onder ons ook op over reeds te tegen toch toen tot u uit uw van veel voor want waren was wat werd wezen wie wil worden wordt zal ze zei zelf zich zij zijn zo zonder zou',
			'pt' => 'a ao aos aquela aquelas aquele aqueles aquilo as até com como da das de dela delas dele deles depois do dos e ela elas ele eles em entre era eram essa essas esse esses esta estas este estes eu foi foram há isso isto já lhe lhes mais mas me mesmo meu meus minha minhas muito na nas nem no nos nossa nossas nosso nossos num numa o os ou para pela pelas pelo pelos por qual quando que quem se seja sem seu seus só sua suas também te tem tinha um uma você vocês',
		);
		$words          = explode( ' ', $lists[ $lang ] ?? $lists['en'] );
		$words          = (array) apply_filters( 'anchormender_stopwords', $words, $lang );
		$cache[ $lang ] = array_fill_keys( $words, true );
		return $cache[ $lang ];
	}

	/**
	 * Tokenise text into stems (with repeats).
	 *
	 * @param string $text Text.
	 * @param string $lang Language.
	 * @return string[]
	 */
	public function tokenize( string $text, string $lang = 'en' ): array {
		$lang  = substr( $lang, 0, 2 );
		$stops = self::stopwords( $lang );
		$text  = mb_strtolower( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) );
		$text  = (string) preg_replace( '/[\'’]s\b/u', '', $text );
		$words = preg_split( '/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$out   = array();
		foreach ( (array) $words as $w ) {
			if ( mb_strlen( $w ) < 3 || mb_strlen( $w ) > 40 || isset( $stops[ $w ] ) || in_array( $w, $this->extra, true ) || is_numeric( $w ) ) {
				continue;
			}
			$stem = self::stem( $w, $lang );
			if ( mb_strlen( $stem ) >= 3 ) {
				$out[] = $stem;
			}
		}
		return $out;
	}

	/**
	 * Term frequencies.
	 *
	 * @param string[] $tokens Tokens.
	 * @return array<string,int>
	 */
	public static function counts( array $tokens ): array {
		$c = array();
		foreach ( $tokens as $t ) {
			$c[ $t ] = ( $c[ $t ] ?? 0 ) + 1;
		}
		return $c;
	}

	/**
	 * Stem.
	 *
	 * @param string $word Word.
	 * @param string $lang Language.
	 */
	public static function stem( string $word, string $lang ): string {
		if ( 'en' === $lang ) {
			return self::porter( $word );
		}
		// Light plural/inflection stripping for other Latin languages.
		$suffixes = array(
			'de' => array( 'ungen', 'heiten', 'keiten', 'ung', 'heit', 'keit', 'en', 'er', 'es', 'e', 's', 'n' ),
			'fr' => array( 'issements', 'issement', 'ements', 'ement', 'aux', 'eux', 'es', 's', 'e' ),
			'es' => array( 'ciones', 'ción', 'mente', 'es', 's' ),
			'it' => array( 'zioni', 'zione', 'mente', 'i', 'e' ),
			'nl' => array( 'heden', 'heid', 'en', 's' ),
			'pt' => array( 'ções', 'ção', 'mente', 'es', 's' ),
		);
		foreach ( $suffixes[ $lang ] ?? array() as $suf ) {
			$len = mb_strlen( $suf );
			if ( mb_strlen( $word ) - $len >= 4 && mb_substr( $word, -$len ) === $suf ) {
				return mb_substr( $word, 0, -$len );
			}
		}
		return $word;
	}

	/**
	 * Simplified Porter stemmer (steps 1a, 1b, 2-ish, 4, 5).
	 *
	 * @param string $w Word.
	 */
	public static function porter( string $w ): string {
		if ( strlen( $w ) < 4 || ! preg_match( '/^[a-z]+$/', $w ) ) {
			return $w;
		}
		// Step 1a.
		if ( substr( $w, -4 ) === 'sses' ) {
			$w = substr( $w, 0, -2 );
		} elseif ( substr( $w, -3 ) === 'ies' ) {
			$w = substr( $w, 0, -2 );
		} elseif ( substr( $w, -2 ) !== 'ss' && substr( $w, -1 ) === 's' && ! in_array( substr( $w, -2 ), array( 'us', 'is' ), true ) ) {
			$w = substr( $w, 0, -1 );
		}
		// Step 1b.
		if ( substr( $w, -3 ) === 'eed' ) {
			if ( self::measure( substr( $w, 0, -3 ) ) > 0 ) {
				$w = substr( $w, 0, -1 );
			}
		} elseif ( preg_match( '/^(.+?)(ed|ing)$/', $w, $m ) && preg_match( '/[aeiouy]/', $m[1] ) ) {
			$w = $m[1];
			if ( preg_match( '/(at|bl|iz)$/', $w ) ) {
				$w .= 'e';
			} elseif ( preg_match( '/([^aeiouylsz])\1$/', $w ) ) {
				$w = substr( $w, 0, -1 );
			} elseif ( 1 === self::measure( $w ) && preg_match( '/[^aeiou][aeiouy][^aeiouwxy]$/', $w ) ) {
				$w .= 'e';
			}
		}
		// Step 1c.
		if ( substr( $w, -1 ) === 'y' && preg_match( '/[aeiouy]/', substr( $w, 0, -1 ) ) ) {
			$w = substr( $w, 0, -1 ) . 'i';
		}
		// Step 2.
		$step2 = array(
			'ational' => 'ate',
			'tional'  => 'tion',
			'enci'    => 'ence',
			'anci'    => 'ance',
			'izer'    => 'ize',
			'abli'    => 'able',
			'alli'    => 'al',
			'entli'   => 'ent',
			'eli'     => 'e',
			'ousli'   => 'ous',
			'ization' => 'ize',
			'ation'   => 'ate',
			'ator'    => 'ate',
			'alism'   => 'al',
			'iveness' => 'ive',
			'fulness' => 'ful',
			'ousness' => 'ous',
			'aliti'   => 'al',
			'iviti'   => 'ive',
			'biliti'  => 'ble',
		);
		foreach ( $step2 as $suf => $rep ) {
			if ( substr( $w, -strlen( $suf ) ) === $suf ) {
				$stem = substr( $w, 0, -strlen( $suf ) );
				if ( self::measure( $stem ) > 0 ) {
					$w = $stem . $rep;
				}
				break;
			}
		}
		// Step 3.
		$step3 = array(
			'icate' => 'ic',
			'ative' => '',
			'alize' => 'al',
			'iciti' => 'ic',
			'ical'  => 'ic',
			'ful'   => '',
			'ness'  => '',
		);
		foreach ( $step3 as $suf => $rep ) {
			if ( substr( $w, -strlen( $suf ) ) === $suf ) {
				$stem = substr( $w, 0, -strlen( $suf ) );
				if ( self::measure( $stem ) > 0 ) {
					$w = $stem . $rep;
				}
				break;
			}
		}
		// Step 4.
		foreach ( array( 'al', 'ance', 'ence', 'er', 'ic', 'able', 'ible', 'ant', 'ement', 'ment', 'ent', 'ion', 'ou', 'ism', 'ate', 'iti', 'ous', 'ive', 'ize' ) as $suf ) {
			if ( substr( $w, -strlen( $suf ) ) === $suf ) {
				$stem = substr( $w, 0, -strlen( $suf ) );
				if ( self::measure( $stem ) > 1 && ( 'ion' !== $suf || preg_match( '/[st]$/', $stem ) ) ) {
					$w = $stem;
				}
				break;
			}
		}
		// Step 5a.
		if ( substr( $w, -1 ) === 'e' ) {
			$stem = substr( $w, 0, -1 );
			$m    = self::measure( $stem );
			if ( $m > 1 || ( 1 === $m && ! preg_match( '/[^aeiou][aeiouy][^aeiouwxy]$/', $stem ) ) ) {
				$w = $stem;
			}
		}
		// Step 5b.
		if ( self::measure( $w ) > 1 && substr( $w, -2 ) === 'll' ) {
			$w = substr( $w, 0, -1 );
		}
		return $w;
	}

	/**
	 * Porter measure m.
	 *
	 * @param string $w Word.
	 */
	private static function measure( string $w ): int {
		$cv = preg_replace( array( '/[^aeiouy]+/', '/[aeiouy]+/' ), array( 'C', 'V' ), $w );
		return (int) preg_match_all( '/VC/', (string) $cv );
	}
}
