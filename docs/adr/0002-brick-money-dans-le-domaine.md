# 0002. brick/money dans le domaine

## Statut

Accepté (RFL-5, appliqué à RFL-6).

## Contexte

L'[ADR 0001](0001-architecture-hexagonale-ddd-leger.md) interdit tout vendor dans le Domain. Or le cœur métier de RateFlow est l'arithmétique monétaire :

- **exactitude décimale** : un `float` ne représente pas 0,1 exactement ; les montants et les taux doivent être calculés en décimal exact ;
- **ISO 4217** : liste des devises en circulation et précision de chacune (EUR 2 décimales, JPY 0, KWD 3) ;
- **arrondis** : un seul arrondi, à la fin de la conversion, en mode bancaire (demi au pair).

Réécrire ces briques serait long et risqué, pour un résultat moins éprouvé.

## Décision

- **brick/money n'est visible que dans le Domain, derrière notre `Money`.** Le Domain peut dépendre du seul espace de noms `Brick\` (`brick/money` et `brick/math`, sa dépendance de calcul décimal). Deptrac le modélise par une couche `Brick` autorisée pour le Domain et pour les tests uniquement ; l'Application, l'Infrastructure et l'UI n'y ont pas accès, et tout autre vendor reste interdit dans le Domain et l'Application.
- Brick est **encapsulé** : il n'apparaît dans aucune signature publique des value objects. `Money` détient un `Brick\Money\Money` privé ; les montants et les taux entrent et sortent en chaînes décimales (`numeric-string`), jamais en `float`. Les autres couches manipulent `Money`, `Currency` et `ExchangeRate`, jamais Brick.
- Les exceptions Brick sont attrapées et traduites en exceptions métier (`InvalidCurrency`, `InvalidAmount`…) ; elles ne sortent pas du Domain.

## Alternatives

- **Implémentation maison** sur `bcmath` : pas de liste ISO 4217 ni de précision par devise ; arrondis à réécrire et à tester.
- **moneyphp/money** (v4.10.0) : inclut aussi les devises ISO et un convertisseur. Son constructeur attend un montant en plus petite unité de la devise (centimes), là où `Brick\Money\Money::of()` accepte un montant décimal (`"12.34"`) ; il requiert l'extension `ext-bcmath`, alors que brick/money et brick/math n'exigent aucune extension PHP ; ses arrondis (`multiply()`, `Converter::convert()`) sont par défaut `ROUND_HALF_UP`, `ROUND_HALF_EVEN` restant disponible. Nos montants et taux arrivant en décimal, l'API de Brick évite une conversion en centimes.
- **Brick hors du Domain, derrière un port** : un port pour de l'arithmétique pure ajouterait de l'indirection sans bénéfice ; le calcul ne fait pas d'I/O et n'a pas vocation à être remplacé à chaud.
- **Exposer directement `Brick\Money\Money`** dans le Domain : plus simple, mais toutes les couches se coupleraient à l'API Brick.

## Conséquences

- Les calculs sont exacts et les arrondis explicites (`RoundingMode::HalfEven`).
- Un changement de version majeure de Brick (ou de bibliothèque) ne touche que l'intérieur de `src/Domain/Money`.
- La liste ISO 4217 suit les mises à jour de `brick/money` : une devise peut apparaître ou être retirée lors d'une mise à jour mineure du paquet.
- Le commentaire de `deptrac.yaml` renvoie à cet ADR ; donner accès à Brick à une autre couche, ou élargir l'exception à un autre vendor, exige un nouvel ADR.
- Un adaptateur (Infrastructure, UI) qui a besoin d'un montant passe par `Money::of()` et `amount()`, sans manipuler Brick.
