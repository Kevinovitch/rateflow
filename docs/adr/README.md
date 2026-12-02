# Architecture Decision Records

Un ADR consigne une décision d'architecture : son contexte, ce qui a été décidé, les alternatives écartées et leurs conséquences. Il explique *pourquoi* le code est ainsi, ce que le code seul ne dit pas.

## Index

| N° | Titre | Statut |
|---|---|---|
| [0001](0001-architecture-hexagonale-ddd-leger.md) | Architecture hexagonale et DDD léger | Partiellement remplacé par [0003](0003-ports-et-doublures-en-memoire.md) (emplacement des ports) |
| [0002](0002-brick-money-dans-le-domaine.md) | brick/money dans le domaine | Accepté |
| [0003](0003-ports-et-doublures-en-memoire.md) | Ports du domaine et doublures en mémoire | Accepté, remplace partiellement [0001](0001-architecture-hexagonale-ddd-leger.md) ; partiellement remplacé par [0015](0015-historique-des-conversions-sur-evenement.md) (port de l'historique) |
| [0004](0004-healthcheck-sonde-de-disponibilite.md) | Healthcheck : une sonde de disponibilité | Accepté |
| [0005](0005-image-de-production.md) | Image Docker de production | Accepté |
| [0006](0006-infrastructure-terraform.md) | Infrastructure AWS décrite avec Terraform | Partiellement remplacé par [0007](0007-deploiement-continu.md) (déploiement manuel) |
| [0007](0007-deploiement-continu.md) | Déploiement continu depuis GitHub Actions | Accepté, remplace partiellement [0006](0006-infrastructure-terraform.md) |
| [0008](0008-doctrine-orm-mapping-xml.md) | Doctrine ORM avec mapping XML hors du domaine | Accepté |
| [0009](0009-jwt-sans-etat-refresh-token.md) | Authentification JWT sans état et refresh token à usage unique | Accepté |
| [0010](0010-precision-des-taux-de-change.md) | Précision des taux de change | Accepté |
| [0011](0011-cache-des-taux-et-repli.md) | Cache des taux de change et repli sur le dernier taux connu | Accepté |
| [0012](0012-messenger-bus-de-queries.md) | Symfony Messenger et bus de queries synchrone | Accepté |
| [0013](0013-frankfurter-api-v2-taux-bce.md) | API v2 de Frankfurter, restreinte aux taux de la BCE | Accepté |
| [0014](0014-bus-de-commandes-et-d-evenements.md) | Bus de commandes et d'événements, commande qui renvoie son résultat | Accepté |
| [0015](0015-historique-des-conversions-sur-evenement.md) | Historique des conversions enregistré sur événement | Accepté, remplace partiellement [0003](0003-ports-et-doublures-en-memoire.md) (port de l'historique) ; partiellement remplacé par [0016](0016-lecture-de-l-historique-des-conversions.md) (lecture de l'historique) |
| [0016](0016-lecture-de-l-historique-des-conversions.md) | Lecture de l'historique des conversions : DBAL, pagination, jours de Paris | Accepté, remplace partiellement [0015](0015-historique-des-conversions-sur-evenement.md) (lecture de l'historique) |
| [0017](0017-limitation-de-debit.md) | Limitation de débit : compteurs Redis, conversions par utilisateur, échecs de connexion | Partiellement remplacé par [0019](0019-journaux-json-et-correlation.md) (IP du client derrière l'équilibreur) |
| [0018](0018-cles-jwt-dans-secrets-manager.md) | Clés JWT de production dans Secrets Manager, hors de l'état Terraform | Accepté |
| [0019](0019-journaux-json-et-correlation.md) | Journaux JSON vers CloudWatch, identifiant de corrélation et proxies de confiance | Accepté, remplace partiellement [0017](0017-limitation-de-debit.md) (IP du client derrière l'équilibreur) |
| [0020](0020-deux-firewalls-session-et-jwt.md) | Deux firewalls, session pour le front et JWT pour l'API, cas d'usage partagés | Accepté |
| [0021](0021-echecs-de-conversion-lus-par-le-front.md) | Échecs de conversion lus par le front sans les exceptions du Domain | Accepté |
| [0023](0023-evolution-d-une-paire.md) | Évolution d'une paire : série BCE de Frankfurter, cache d'une heure sans repli | Accepté |

## Mode d'emploi

- **Quand en écrire un** : choix structurant ou coûteux à défaire (architecture, dépendance majeure, convention transverse), ou toute exception à une règle existante.
- **Nom du fichier** : `NNNN-titre-en-kebab-case.md`, numéroté à la suite (le numéro n'est jamais réutilisé).
- **Format court** : sections *Statut*, *Contexte*, *Décision*, *Alternatives*, *Conséquences* ; une page au plus.
- **Statuts** : `Proposé`, `Accepté`, `Remplacé par NNNN`, `Partiellement remplacé par NNNN (point concerné)`, `Abandonné`.
- **Immuabilité** : un ADR accepté n'est plus réécrit. Pour changer de cap, on écrit un nouvel ADR et on passe l'ancien à `Remplacé par NNNN`.
- **Traçabilité** : l'ADR est livré dans la même pull request que le code qu'il justifie, et le code ou la configuration concernés y renvoient (par exemple `deptrac.yaml` vers l'ADR 0002).
- Ajouter la ligne correspondante dans l'index ci-dessus.
