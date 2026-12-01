# 0010. Précision des taux de change

## Statut

Accepté (RFL-45).

## Contexte

`ExchangeRate` refusait tout taux de plus de 6 décimales. Or Frankfurter publie les taux de référence de la BCE avec davantage de précision pour les devises de faible valeur unitaire : `GET /latest?base=IDR&symbols=EUR` répond `0.000049935` (9 décimales). Ces paires étaient donc « indisponibles » (`ExchangeRateUnavailable`), alors que le fournisseur les cote.

Deux précisions sont en jeu et ne doivent pas être confondues :

- celle du **taux**, une donnée publiée par un tiers, que nous ne devons pas altérer ;
- celle du **montant converti**, imposée par la devise de cotation (ISO 4217 : EUR 2 décimales, JPY 0, KWD 3).

## Décision

- **Le taux est conservé exactement tel que publié, au plus 12 décimales** (`ExchangeRate::MAX_DECIMALS = 12`). Les zéros non significatifs ne comptent pas (`1.2500` vaut `1.25`).
- **Au-delà de 12 décimales, le taux est refusé** (`InvalidExchangeRate::tooPrecise`, traduit en `ExchangeRateUnavailable` par l'adaptateur), **jamais arrondi en douce** : un taux arrondi ne serait plus celui du fournisseur, et l'écart passerait inaperçu.
- Les autres invariants sont inchangés : taux nul, négatif ou non décimal refusé ; base et cotation distinctes.
- **Le taux reste un décimal exact de bout en bout** : nombre JSON relu tel qu'écrit par l'adaptateur (`LatestRatesResponse`), chaîne décimale à l'entrée et à la sortie de `ExchangeRate`, `BigDecimal` à l'intérieur ([ADR 0002](0002-brick-money-dans-le-domaine.md)). Aucun `float`.
- **Seul le montant converti est arrondi**, une seule fois, à la précision de la devise de cotation via `Money`, en mode bancaire explicite (`RoundingMode::HalfEven`). Le produit montant × taux est calculé exactement avant cet arrondi. Exemple : 1 000 000 IDR × 0,000049935 = 49,935 → 49,94 EUR.

## Alternatives

- **Garder 6 décimales** : les paires vers ou depuis des devises de faible valeur (IDR, VND…) restent indisponibles, ou il faudrait arrondir le taux publié, ce qui fausse les conversions de gros montants (1 000 000 IDR au taux arrondi `0.00005` donnerait 50,00 EUR au lieu de 49,94).
- **Limite en chiffres significatifs** (par exemple 6 ou 8) : plus fidèle à la façon dont la BCE publie, mais la règle devient moins lisible, dépend de l'ordre de grandeur du taux et n'est plus une borne simple sur l'échelle du `BigDecimal`. 12 décimales couvrent les taux publiés avec une marge confortable.
- **Pas de limite** : rien ne borne alors un taux aberrant (erreur de fournisseur, notation inattendue) ni la taille des valeurs stockées.
- **`float`** : ne représente pas exactement la plupart des décimaux (`0.1 + 0.2 = 0.30000000000000004`) et sérialise les petits taux en notation scientifique (`json_encode(0.000049935)` donne `4.9935e-5`) ; exclu par l'[ADR 0002](0002-brick-money-dans-le-domaine.md).

## Conséquences

- Les paires cotées par Frankfurter avec jusqu'à 12 décimales deviennent disponibles ; un taux plus précis reste indisponible et le signale au lieu d'être arrondi.
- Un stockage du taux (persistance des conversions, cache) doit prévoir une échelle d'au moins 12 décimales.
- Changer la limite, ou décider d'arrondir le taux, exige un nouvel ADR.
