# 0021. Échecs de conversion lus par le front sans les exceptions du Domain

## Statut

Accepté (RFL-27).

## Contexte

La page `/conversion` du front (RFL-27) envoie la commande de `POST /api/v1/conversions`, `ConvertCurrencyCommand`, sur le même `CommandBus`, et propose les devises de la query `ListCurrencies` ([ADR 0014](0014-bus-de-commandes-et-d-evenements.md), [ADR 0012](0012-messenger-bus-de-queries.md)). Elle doit afficher en français les refus de saisie, sous le champ concerné, et un message, jamais une 500, quand les taux sont indisponibles. Or :

- `deptrac.yaml` limite le front (couche `UIWeb`) à l'Application ([ADR 0020](0020-deux-firewalls-session-et-jwt.md)) ; `ConvertCurrencyCommand` vit dans `src/Application/Conversion`, sous-couche `ConvertCurrency` sortie de l'Application pour l'[ADR 0015](0015-historique-des-conversions-sur-evenement.md), à laquelle `UIWeb` n'avait pas accès ;
- `InvalidConversionInput` ne porte qu'un message anglais par champ, celui de l'API, parfois composé (« Amount "100.123" has more than 2 decimal(s), the precision of EUR. ») ;
- l'indisponibilité est signalée par des exceptions du Domain (`ExchangeRateUnavailable`, sa sous-classe `UnsupportedCurrency`, `CurrencyCatalogUnavailable`), que l'API traduit par `exception_to_status` (503, 422) et que le front ne peut pas connaître.

## Décision

- **`UIWeb` peut dépendre de `ConvertCurrency`** : c'est l'Application (commande, résultat, refus), toujours sans Domain ni Infrastructure.
- **Motif par champ refusé** : `InvalidConversionInput::refusals()` rend, à côté de `errors()` (inchangé), un `ConversionInputRefusal` par champ (montant non décimal, trop précis, non positif, au-delà du plafond ; devise inconnue, hors catalogue). Le front choisit son message français d'après le motif ; il ne lit pas le message anglais et ne refait aucune validation.
- **Classement des indisponibilités dans l'Application** : `ConversionUnavailability::of(\Throwable)` lit les exceptions du Domain et rend `RatesUnavailable` (ni taux ni liste des devises, frais ou derniers connus : message « Les taux de change sont momentanément indisponibles… », statut 503), `PairNotQuoted` (paire non cotée : erreur sous la devise cible, 422) ou `null` (exception relancée). Les handlers ne changent pas : ils lèvent toujours les exceptions du Domain, que l'API traduit comme avant.
- **Le front ne valide que la présence** (`ConversionData`) ; les listes de devises refusent d'elles-mêmes une valeur absente du catalogue. Il accepte la virgule décimale (« 12,50 » devient « 12.50 ») : lecture de la saisie, pas une règle métier.
- **Présentation des nombres** par le filtre Twig `fr_decimal` (et `fr_rate` : au moins 4 décimales, complétées par des zéros, jamais tronquées), qui réécrit la chaîne décimale sans float. L'API et la base ne changent pas.

## Alternatives

- **Faire traduire par le handler les exceptions du Domain en exceptions de l'Application**, comme `RegistrationRefused` (ADR 0020) : changerait les classes lues par `exception_to_status`, le journal des erreurs (ADR 0019) et l'API, et devrait aussi toucher `ListCurrenciesHandler` ; pour un besoin du seul front.
- **Ouvrir `UIWeb` au Domain** pour attraper ses exceptions : contraire à la règle posée par l'ADR 0020.
- **Traduire les messages anglais** (catalogue de traduction indexé par message) : messages composés de valeurs, couplage au texte exact de l'API.
- **Lire le statut dans `exception_to_status`** depuis le front : dépendrait de la configuration d'API Platform pour afficher une page Twig.
- **Valider dans le formulaire** (positif, décimales, plafond) : doublerait les règles du cas d'usage.

## Conséquences

- Un nouveau refus dans `ConvertCurrencyHandler` ajoute un cas à `ConversionInputRefusal` ; le `match` du front (`App\UI\Web\ConversionController`) devient alors incomplet et PHPStan le signale.
- Une nouvelle exception d'indisponibilité du Domain doit être ajoutée à `exception_to_status` (API) et à `ConversionUnavailability` (front).
- La limitation de débit des conversions ([ADR 0017](0017-limitation-de-debit.md)) reste attachée à la route de l'API : les conversions du front n'y sont pas soumises.
