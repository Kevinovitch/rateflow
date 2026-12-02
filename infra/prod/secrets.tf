# Un secret par variable d'environnement sensible, injecté dans le conteneur app par la définition
# de tâche (ecs.tf). Les valeurs de DATABASE_URL, REDIS_URL et APP_SECRET sont générées ici :
# aucune n'est saisie ni versionnée, mais elles figurent dans l'état Terraform, chiffré dans S3
# (ADR 0006). Celles des clés JWT, en fin de fichier, restent hors de l'état (ADR 0018).

# Alphanumériques seulement : aucun encodage nécessaire dans les URL de connexion
resource "random_password" "db" {
  length  = 32
  special = false
}

resource "random_password" "app_secret" {
  length  = 64
  special = false
}

locals {
  secrets = {
    # sslmode=require : RDS impose TLS ; la vérification du certificat (verify-full) demanderait
    # le bundle CA RDS dans l'image
    DATABASE_URL = "postgresql://${aws_db_instance.main.username}:${random_password.db.result}@${aws_db_instance.main.address}:${aws_db_instance.main.port}/${aws_db_instance.main.db_name}?serverVersion=16&charset=utf8&sslmode=require"
    # rediss:// : TLS vers ElastiCache, certificat vérifié avec les CA du système
    REDIS_URL  = "rediss://${aws_elasticache_replication_group.main.primary_endpoint_address}:${aws_elasticache_replication_group.main.port}"
    APP_SECRET = random_password.app_secret.result
  }
}

resource "aws_secretsmanager_secret" "main" {
  # Clés non sensibles : seules les valeurs le sont
  for_each = toset(["DATABASE_URL", "REDIS_URL", "APP_SECRET"])

  name        = "${var.name}/prod/${each.key}"
  description = "Variable d'environnement ${each.key} de RateFlow"
  # Suppression immédiate au destroy : le nom est réutilisable dès l'apply suivant
  recovery_window_in_days = 0
}

resource "aws_secretsmanager_secret_version" "main" {
  for_each = aws_secretsmanager_secret.main

  secret_id     = each.value.id
  secret_string = local.secrets[each.key]
}

# Clés JWT (RFL-44, ADR 0018) : Terraform crée les secrets, jamais leurs valeurs. Pas de
# aws_secretsmanager_secret_version : la paire RS256 et sa passphrase sont générées et déposées
# par infra/scripts/jwt-keys.sh, après l'apply et avant le démarrage du service (README) ; elles
# ne passent ni par le code, ni par Terraform, ni par son état.
# Chiffrés avec la clé gérée par AWS (aws/secretsmanager) : aucune CMK, donc aucun kms:Decrypt.
resource "aws_secretsmanager_secret" "jwt" {
  for_each = toset(["JWT_SECRET_KEY", "JWT_PUBLIC_KEY", "JWT_PASSPHRASE"])

  name                    = "${var.name}/prod/${each.key}"
  description             = "Variable d'environnement ${each.key} de RateFlow (valeur déposée par jwt-keys.sh)"
  recovery_window_in_days = 0
}
