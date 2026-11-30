# 0001. Architecture hexagonale et DDD léger

## Statut

Partiellement remplacé par [0003](0003-ports-et-doublures-en-memoire.md) (emplacement des ports).

## Contexte

RateFlow convertit des montants entre devises à partir de taux fournis par un service externe (Frankfurter), avec authentification, persistance et cache. Les règles métier (exactitude décimale, arrondis, validité des devises) sont peu nombreuses mais critiques ; les briques techniques (fournisseur de taux, base, cache, framework) sont, elles, susceptibles de changer. Le projet doit aussi rester lisible et testable rapidement.

## Décision

- **Architecture hexagonale** en quatre couches sous `src/` :
  - `Domain` : modèle métier pur, sans framework ni I/O ;
  - `Application` : cas d'usage, ports (interfaces) vers l'extérieur ; ne dépend que du Domain ;
  - `Infrastructure` : adaptateurs des ports (HTTP Frankfurter, Doctrine, Redis…) ;
  - `UI` : points d'entrée (API Platform, contrôleurs, traduction des exceptions en Problem Details).
- Les dépendances pointent vers le centre : `UI`/`Infrastructure` → `Application` → `Domain`.
- **DDD léger** : value objects immuables (`Money`, `Currency`, `ExchangeRate`), exceptions métier nommées, langage du domaine dans le code. Pas d'agrégats complexes, pas de domain events, un seul bounded context.
- **Vérification automatique** par Deptrac (`deptrac.yaml`) en local (`make deptrac`) et en CI (job `architecture`) : une dépendance interdite fait échouer le build. Le Domain et l'Application n'ont accès à aucun vendor, à l'exception documentée de Brick dans le Domain ([ADR 0002](0002-brick-money-dans-le-domaine.md)).

## Alternatives

- **Architecture Symfony standard** (contrôleurs, services, entités Doctrine) : plus rapide au départ, mais le métier se mêle au framework et aux entités, et se teste moins bien en isolation.
- **DDD complet** (agrégats, événements, contextes multiples, CQRS) : disproportionné pour un seul contexte métier de taille modeste.
- **Règles d'architecture par convention seule** (sans Deptrac) : elles s'érodent sans que personne ne le voie.

## Conséquences

- Le Domain se teste en tests unitaires purs, rapides, avec une couverture exigée de 95 % (`make coverage`).
- Plus de fichiers et d'indirections (ports et adaptateurs) qu'une application Symfony classique.
- Le mapping Doctrine se fera hors des classes du domaine (XML ou classes d'Infrastructure), pas par attributs dans `src/Domain`.
- Toute nouvelle dépendance du Domain vers un vendor exige un ADR et une modification explicite de `deptrac.yaml`.
