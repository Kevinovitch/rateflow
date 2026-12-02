# 0014. Bus de commandes et d'événements, commande qui renvoie son résultat

## Statut

Accepté (RFL-14).

## Contexte

RFL-14 expose la conversion d'un montant (`POST /api/v1/conversions`). C'est la première écriture du CQRS léger : l'[ADR 0012](0012-messenger-bus-de-queries.md) a posé le bus de queries et renvoyé à ce ticket le bus de commandes. L'historique des conversions (RFL-15) devra être alimenté par chaque conversion réussie, sans que la conversion connaisse l'historique. Rien n'est encore enregistré : la conversion calcule un résultat que l'appelant attend dans la réponse HTTP.

Le montant est saisi par l'utilisateur. Un nombre JSON (`100.1`) est lu en float par tout décodeur JSON standard : sa valeur exacte est perdue avant d'atteindre le domaine, qui ne manipule que des décimaux exacts ([ADR 0002](0002-brick-money-dans-le-domaine.md), [ADR 0010](0010-precision-des-taux-de-change.md)).

## Décision

- **`command.bus`**, bus Messenger synchrone (`config/packages/messenger.yaml`), derrière le port `App\Application\Bus\CommandBus` (`dispatch(Command): TResult`), implémenté par `App\Infrastructure\Bus\MessengerCommandBus` sur le modèle de `MessengerQueryBus` : un handler exactement (`HandleTrait`), exception du handler déballée de `HandlerFailedException`. Marqueurs `Command<TResult>` et `CommandHandler`, handlers enregistrés par `_instanceof` (`config/services.yaml`).
- **La commande renvoie son résultat** (`ConvertCurrencyCommand` → `ConversionResult`, en chaînes). Écart assumé au CQRS strict, où une commande ne renvoie rien et le client relit le résultat par une query : il n'y a rien à relire, la conversion n'étant pas enregistrée. Une écriture suivie d'une lecture serait de la complexité sans usage (YAGNI).
- **`event.bus`**, bus Messenger synchrone qui accepte un événement sans écouteur (`allow_no_handlers`), derrière le port `App\Application\Bus\EventBus` (`publish(Event): void`), implémenté par `MessengerEventBus`. Chaque écouteur est appelé dans la requête ; la première exception d'un écouteur est relancée déballée. `ConvertCurrencyHandler` publie `ConversionPerformed` (utilisateur, montant source, montant converti, taux, date du taux, instant donné par `Clock`) une seule fois, après une conversion réussie, jamais en cas d'échec. Aucun écouteur dans ce ticket : RFL-15 ajoutera celui de l'historique, sans toucher au handler.
- **Le montant est une chaîne décimale** (`"100"`, `"12.50"`) : un nombre JSON est refusé en 422 ciblant `amount` (typage strict de `MapRequestPayload`). Aucun float de bout en bout : validation par expression régulière, puis `Money` (brick/money) pour la précision, le signe et le plafond. Le montant doit être strictement positif et avoir au plus le nombre de décimales de la devise source (`100.123` EUR est refusé, jamais arrondi).
- **Plafond : 1 000 000 000** (un milliard d'unités de la devise source, inclus ; `ConvertCurrencyHandler::MAX_AMOUNT`). Bien au-delà de toute conversion d'un particulier, il borne les entrées absurdes (chaînes de milliers de chiffres) et le résultat : au plus fort écart entre deux devises de la BCE (environ 2 × 10⁴ entre la livre et la roupie indonésienne), un montant converti reste sous 10¹⁴, soit moins de 10¹⁶ en unités mineures, loin de la limite d'un entier signé 64 bits (9,2 × 10¹⁸) et d'une colonne `NUMERIC` raisonnable pour l'historique (RFL-15). Le plafond s'exprime en unités de la devise source, quelle qu'elle soit : c'est une borne de saisie, pas une limite de valeur.
- **Validation dans le handler**, chaque refus ciblant son champ (`InvalidConversionInput`, traduite en violations par `ConversionController`) : les devises contre `CurrencyCatalog` (avec son cache), lu une fois par conversion. L'UI ne vérifie que la forme du corps (trois chaînes non vides).

## Alternatives

- **Commande sans résultat, puis query** : CQRS strict, mais rien n'est stocké à relire avant RFL-15 ; il faudrait un identifiant et un stockage pour la seule beauté du modèle.
- **Appel direct du handler** depuis le contrôleur (comme `RegisterUserHandler`) : écarté par l'ADR 0012 pour les mêmes raisons (rien d'uniforme entre les points d'entrée).
- **Écrire l'historique dans le handler de conversion** : le couplerait à la persistance, que RFL-15 introduit ; l'événement laisse la conversion ignorer qui l'écoute.
- **Bus d'événements asynchrone** : un écouteur d'historique perdu ou en retard romprait l'attente de l'utilisateur, qui consulte son historique juste après ; aucun worker n'est exploité. Un transport pourra être ajouté par un nouvel ADR.
- **Montant en nombre JSON** : usuel, mais `100.1` n'existe pas exactement en float ; décoder avec `JSON_BIGINT_AS_STRING` ne vaut que pour les entiers.
- **Aucun plafond** : brick/money calcule en précision arbitraire, mais un montant sans borne n'a pas de sens métier et rendrait incertain le stockage de l'historique.

## Conséquences

- Une nouvelle écriture = une commande, un handler `CommandHandler`, un appel à `CommandBus::dispatch()` ; `bin/console debug:messenger` liste les trois bus.
- Un événement se publie sans écouteur ; un écouteur qui échoue fait échouer la requête (bus synchrone), ce que RFL-15 devra assumer ou traiter.
- Deux devises identiques donnent le taux `1`, daté de l'instant de la conversion, sans appel au fournisseur de taux (`ExchangeRate` refuse deux devises identiques). L'historique (RFL-15) devra donc représenter cette conversion sans `ExchangeRate`.
- Le taux rendu est celui du domaine, sans zéro non significatif (`1.0850` publié est rendu `"1.085"`, ADR 0010).
