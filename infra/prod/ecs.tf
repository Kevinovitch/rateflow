# Une tâche Fargate à deux conteneurs (ADR 0005) : web (nginx, 8080, exposé à l'ALB) transmet
# à app (PHP-FPM) sur 127.0.0.1:9000, les conteneurs d'une tâche partageant leur interface réseau.

resource "aws_ecs_cluster" "main" {
  name = var.name

  # Désactivé pour le coût (métriques CloudWatch facturées)
  setting {
    name  = "containerInsights"
    value = "disabled"
  }
}

# Rôles IAM

data "aws_iam_policy_document" "ecs_tasks_assume" {
  statement {
    actions = ["sts:AssumeRole"]

    principals {
      type        = "Service"
      identifiers = ["ecs-tasks.amazonaws.com"]
    }
  }
}

# Rôle d'exécution : utilisé par l'agent ECS pour démarrer la tâche (pull, journaux, secrets),
# limité aux ressources RateFlow (pas de politique gérée AmazonECSTaskExecutionRolePolicy, trop large)
resource "aws_iam_role" "execution" {
  name               = "${var.name}-ecs-execution"
  assume_role_policy = data.aws_iam_policy_document.ecs_tasks_assume.json
}

data "aws_iam_policy_document" "execution" {
  # GetAuthorizationToken ne se restreint pas à une ressource
  statement {
    sid       = "EcrAuth"
    actions   = ["ecr:GetAuthorizationToken"]
    resources = ["*"]
  }

  statement {
    sid = "EcrPull"
    actions = [
      "ecr:BatchCheckLayerAvailability",
      "ecr:BatchGetImage",
      "ecr:GetDownloadUrlForLayer",
    ]
    resources = [for repository in aws_ecr_repository.main : repository.arn]
  }

  statement {
    sid       = "Logs"
    actions   = ["logs:CreateLogStream", "logs:PutLogEvents"]
    resources = [for group in aws_cloudwatch_log_group.main : "${group.arn}:*"]
  }

  statement {
    sid       = "Secrets"
    actions   = ["secretsmanager:GetSecretValue"]
    resources = [for secret in aws_secretsmanager_secret.main : secret.arn]
  }

  # Clés JWT (ADR 0018) : ces trois ARN seulement. Clé KMS gérée par AWS : pas de kms:Decrypt.
  statement {
    sid       = "JwtSecrets"
    actions   = ["secretsmanager:GetSecretValue"]
    resources = [for secret in aws_secretsmanager_secret.jwt : secret.arn]
  }
}

resource "aws_iam_role_policy" "execution" {
  name   = "${var.name}-ecs-execution"
  role   = aws_iam_role.execution.id
  policy = data.aws_iam_policy_document.execution.json
}

# Rôle de tâche : celui du code applicatif, sans aucune permission pour l'instant
resource "aws_iam_role" "task" {
  name               = "${var.name}-ecs-task"
  assume_role_policy = data.aws_iam_policy_document.ecs_tasks_assume.json
}

# Définition de tâche

locals {
  # Variables non sensibles du conteneur app. TRUSTED_PROXIES (ADR 0019) : l'ALB est dans le VPC, ses
  # adresses changent ; Symfony ne croit X-Forwarded-For, -Proto et -Port que des requêtes venues de ce bloc
  app_environment = [
    { name = "APP_ENV", value = "prod" },
    { name = "TRUSTED_PROXIES", value = var.vpc_cidr },
  ]

  # Pilote awslogs : stdout et stderr de chaque conteneur vont à son groupe CloudWatch (logs.tf). Le
  # conteneur app y écrit une ligne JSON par record Monolog (ADR 0019)
  log_configuration = {
    for container in ["app", "web"] : container => {
      logDriver = "awslogs"
      options = {
        awslogs-group         = aws_cloudwatch_log_group.main[container].name
        awslogs-region        = var.aws_region
        awslogs-stream-prefix = "ecs"
      }
    }
  }
}

resource "aws_ecs_task_definition" "main" {
  family                   = var.name
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = 256
  memory                   = 512
  execution_role_arn       = aws_iam_role.execution.arn
  task_role_arn            = aws_iam_role.task.arn

  # Les images sont construites en amd64 (make prod-build)
  runtime_platform {
    operating_system_family = "LINUX"
    cpu_architecture        = "X86_64"
  }

  container_definitions = jsonencode([
    {
      name        = "app"
      image       = "${aws_ecr_repository.main["app"].repository_url}:${var.image_tag}"
      essential   = true
      environment = local.app_environment
      # Lus dans Secrets Manager par le rôle d'exécution au démarrage de la tâche. Les clés JWT
      # arrivent par leur contenu (PEM) dans JWT_SECRET_KEY et JWT_PUBLIC_KEY : Lexik l'accepte
      # tel quel, aucun fichier n'est écrit dans le conteneur (ADR 0018)
      secrets = [
        for name, secret in merge(aws_secretsmanager_secret.main, aws_secretsmanager_secret.jwt) : {
          name      = name
          valueFrom = secret.arn
        }
      ]
      logConfiguration = local.log_configuration["app"]
    },
    {
      name      = "web"
      image     = "${aws_ecr_repository.main["web"].repository_url}:${var.image_tag}"
      essential = true
      portMappings = [
        { containerPort = 8080, protocol = "tcp" },
      ]
      environment = [
        { name = "PHP_FPM_UPSTREAM", value = "127.0.0.1:9000" },
      ]
      dependsOn = [
        { containerName = "app", condition = "START" },
      ]
      logConfiguration = local.log_configuration["web"]
    },
  ])

  # Les secrets doivent avoir une valeur avant le premier démarrage d'une tâche. Celles des clés
  # JWT, hors Terraform, sont déposées par infra/scripts/jwt-keys.sh avant le démarrage du service
  depends_on = [aws_secretsmanager_secret_version.main]
}

# Service

resource "aws_ecs_service" "main" {
  name             = var.name
  cluster          = aws_ecs_cluster.main.id
  task_definition  = aws_ecs_task_definition.main.arn
  desired_count    = var.desired_count
  launch_type      = "FARGATE"
  platform_version = "LATEST"
  propagate_tags   = "SERVICE"

  # Sous-réseaux publics avec IP publique : sortie vers ECR, Secrets Manager et CloudWatch
  # sans NAT Gateway ; l'entrée reste fermée par le groupe de sécurité (8080 depuis l'ALB)
  network_configuration {
    subnets          = aws_subnet.public[*].id
    security_groups  = [aws_security_group.tasks.id]
    assign_public_ip = true
  }

  load_balancer {
    target_group_arn = aws_lb_target_group.web.arn
    container_name   = "web"
    container_port   = 8080
  }

  # Laisse le temps à PHP-FPM et nginx de démarrer avant que les échecs de /health comptent
  health_check_grace_period_seconds = 60

  deployment_minimum_healthy_percent = 100
  deployment_maximum_percent         = 200

  # Un déploiement dont les tâches n'atteignent pas l'état sain revient à la révision précédente
  deployment_circuit_breaker {
    enable   = true
    rollback = true
  }

  # La révision en service est choisie par le déploiement continu (ADR 0007) : sans cela,
  # terraform apply ramènerait la révision portant var.image_tag, donc une image plus ancienne.
  lifecycle {
    ignore_changes = [task_definition]
  }

  # Le target group doit être rattaché à l'ALB avant la création du service
  depends_on = [aws_lb_listener.http, aws_iam_role_policy.execution]
}
