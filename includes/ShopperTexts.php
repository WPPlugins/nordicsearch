<?php
/**
 * Texts shoppers see, in the languages the search supports. Used only until WordPress has its own translation of a text.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

/** Built-in shopper texts per language. */
final class ShopperTexts {

	/** Language code => English text => translated text. */
	const TEXTS = array(
		'da' => array(
			'No products found' => 'Ingen produkter fundet',
			'See all results (%d)' => 'Se alle resultater (%d)',
			'See all results' => 'Se alle resultater',
			'Out of stock' => 'Ikke på lager',
			'Searching…' => 'Søger …',
			'%d suggestions available. Use up and down arrows to browse.' => '%d forslag tilgængelige. Brug piletasterne op og ned til at bladre.',
			'Search is temporarily unavailable' => 'Søgningen er midlertidigt utilgængelig',
			'SKU' => 'Varenummer',
			'Close' => 'Luk',
			'Categories' => 'Kategorier',
			'Brands' => 'Mærker',
			'Products' => 'Produkter',
			'Go to: %s' => 'Gå til: %s',
			'Search products' => 'Søg efter produkter',
			'Type to open the search' => 'Skriv for at åbne søgningen',
			'Search products…' => 'Søg efter produkter …',
			'Search' => 'Søg',
		),
		'de' => array(
			'No products found' => 'Keine Produkte gefunden',
			'See all results (%d)' => 'Alle Ergebnisse anzeigen (%d)',
			'See all results' => 'Alle Ergebnisse anzeigen',
			'Out of stock' => 'Nicht auf Lager',
			'Searching…' => 'Suche läuft …',
			'%d suggestions available. Use up and down arrows to browse.' => '%d Vorschläge verfügbar. Mit den Pfeiltasten nach oben und unten auswählen.',
			'Search is temporarily unavailable' => 'Die Suche ist vorübergehend nicht verfügbar',
			'SKU' => 'Artikelnummer',
			'Close' => 'Schließen',
			'Categories' => 'Kategorien',
			'Brands' => 'Marken',
			'Products' => 'Produkte',
			'Go to: %s' => 'Gehe zu: %s',
			'Search products' => 'Produkte suchen',
			'Type to open the search' => 'Tippen Sie, um die Suche zu öffnen',
			'Search products…' => 'Produkte suchen …',
			'Search' => 'Suchen',
		),
		'nb' => array(
			'No products found' => 'Fant ingen produkter',
			'See all results (%d)' => 'Se alle treff (%d)',
			'See all results' => 'Se alle treff',
			'Out of stock' => 'Utsolgt',
			'Searching…' => 'Søker …',
			'%d suggestions available. Use up and down arrows to browse.' => '%d forslag tilgjengelig. Bruk pil opp og pil ned for å bla.',
			'Search is temporarily unavailable' => 'Søk er midlertidig utilgjengelig',
			'SKU' => 'Varenummer',
			'Close' => 'Lukk',
			'Categories' => 'Kategorier',
			'Brands' => 'Merker',
			'Products' => 'Produkter',
			'Go to: %s' => 'Gå til: %s',
			'Search products' => 'Søk etter produkter',
			'Type to open the search' => 'Skriv for å åpne søket',
			'Search products…' => 'Søk etter produkter …',
			'Search' => 'Søk',
		),
		'sv' => array(
			'No products found' => 'Inga produkter hittades',
			'See all results (%d)' => 'Visa alla resultat (%d)',
			'See all results' => 'Visa alla resultat',
			'Out of stock' => 'Slut i lager',
			'Searching…' => 'Söker…',
			'%d suggestions available. Use up and down arrows to browse.' => '%d förslag tillgängliga. Bläddra med upp- och nedpilarna.',
			'Search is temporarily unavailable' => 'Sökningen är tillfälligt otillgänglig',
			'SKU' => 'Artikelnummer',
			'Close' => 'Stäng',
			'Categories' => 'Kategorier',
			'Brands' => 'Varumärken',
			'Products' => 'Produkter',
			'Go to: %s' => 'Gå till: %s',
			'Search products' => 'Sök produkter',
			'Type to open the search' => 'Skriv för att öppna sökningen',
			'Search products…' => 'Sök produkter…',
			'Search' => 'Sök',
		),
		'fr' => array(
			'No products found' => 'Aucun produit trouvé',
			'See all results (%d)' => 'Voir tous les résultats (%d)',
			'See all results' => 'Voir tous les résultats',
			'Out of stock' => 'En rupture de stock',
			'Searching…' => 'Recherche en cours…',
			'%d suggestions available. Use up and down arrows to browse.' => '%d suggestions disponibles. Utilisez les flèches haut et bas pour naviguer.',
			'Search is temporarily unavailable' => 'La recherche est temporairement indisponible',
			'SKU' => 'UGS',
			'Close' => 'Fermer',
			'Categories' => 'Catégories',
			'Brands' => 'Marques',
			'Products' => 'Produits',
			'Go to: %s' => 'Aller à : %s',
			'Search products' => 'Rechercher des produits',
			'Type to open the search' => 'Saisissez pour ouvrir la recherche',
			'Search products…' => 'Rechercher des produits…',
			'Search' => 'Rechercher',
		),
		'es' => array(
			'No products found' => 'No se han encontrado productos',
			'See all results (%d)' => 'Ver todos los resultados (%d)',
			'See all results' => 'Ver todos los resultados',
			'Out of stock' => 'Agotado',
			'Searching…' => 'Buscando…',
			'%d suggestions available. Use up and down arrows to browse.' => '%d sugerencias disponibles. Usa las flechas arriba y abajo para navegar.',
			'Search is temporarily unavailable' => 'La búsqueda no está disponible temporalmente',
			'Close' => 'Cerrar',
			'Categories' => 'Categorías',
			'Brands' => 'Marcas',
			'Products' => 'Productos',
			'Go to: %s' => 'Ir a: %s',
			'Search products' => 'Buscar productos',
			'Type to open the search' => 'Escribe para abrir la búsqueda',
			'Search products…' => 'Buscar productos…',
			'Search' => 'Buscar',
		),
		'it' => array(
			'No products found' => 'Nessun prodotto trovato',
			'See all results (%d)' => 'Vedi tutti i risultati (%d)',
			'See all results' => 'Vedi tutti i risultati',
			'Out of stock' => 'Esaurito',
			'Searching…' => 'Ricerca in corso…',
			'%d suggestions available. Use up and down arrows to browse.' => '%d suggerimenti disponibili. Usa le frecce su e giù per scorrere.',
			'Search is temporarily unavailable' => 'La ricerca è temporaneamente non disponibile',
			'Close' => 'Chiudi',
			'Categories' => 'Categorie',
			'Brands' => 'Marchi',
			'Products' => 'Prodotti',
			'Go to: %s' => 'Vai a: %s',
			'Search products' => 'Cerca prodotti',
			'Type to open the search' => 'Digita per aprire la ricerca',
			'Search products…' => 'Cerca prodotti…',
			'Search' => 'Cerca',
		),
		'nl' => array(
			'No products found' => 'Geen producten gevonden',
			'See all results (%d)' => 'Alle resultaten bekijken (%d)',
			'See all results' => 'Alle resultaten bekijken',
			'Out of stock' => 'Niet op voorraad',
			'Searching…' => 'Zoeken…',
			'%d suggestions available. Use up and down arrows to browse.' => '%d suggesties beschikbaar. Gebruik de pijltjestoetsen omhoog en omlaag om te bladeren.',
			'Search is temporarily unavailable' => 'Zoeken is tijdelijk niet beschikbaar',
			'Close' => 'Sluiten',
			'Categories' => 'Categorieën',
			'Brands' => 'Merken',
			'Products' => 'Producten',
			'Go to: %s' => 'Ga naar: %s',
			'Search products' => 'Producten zoeken',
			'Type to open the search' => 'Typ om de zoekfunctie te openen',
			'Search products…' => 'Producten zoeken…',
			'Search' => 'Zoeken',
		),
	);

	/** Hooks the texts in on the shop, not in the admin. */
	public static function init() {
		if ( ! is_admin() ) {
			add_filter( 'gettext_nordicsearch', array( __CLASS__, 'text' ), 10, 2 );
		}
	}

	/**
	 * Returns the built-in text when WordPress found no translation.
	 *
	 * @param string $translation Text from WordPress.
	 * @param string $text        English text.
	 * @return string
	 */
	public static function text( $translation, $text ) {
		if ( $translation !== $text ) {
			return $translation;
		}
		$lang = strtolower( substr( (string) determine_locale(), 0, 2 ) );
		return isset( self::TEXTS[ $lang ][ $text ] ) ? self::TEXTS[ $lang ][ $text ] : $translation;
	}
}
