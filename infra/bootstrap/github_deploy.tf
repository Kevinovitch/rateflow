# Déploiement continu depuis GitHub Actions (RFL-23, docs/adr/0007-deploiement-continu.md).
# Fédération OIDC : le workflow échange son jeton GitHub contre des identifiants AWS temporaires,
# aucune clé d'accès n'est stockée. Le rôle vit ici, et non dans prod/, pour survivre aux
# terraform destroy de l'environnement entre deux démos.
# Les ressources de prod visées par la politique n'existent pas forcément : leurs ARN sont
# construits à partir du compte, de la région et des noms (var.name, comme dans infra/prod).

variable "github_repository" {
  description = "Dépôt GitHub autorisé à déployer, au format propriétaire/dépôt"
  type        = string

  validation {
    condition     = can(regex("^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$", var.github_repository))
    error_message = "github_repository doit être au format propriétaire/dépôt."
  }
}

variable "github_environment" {
  description = "Environnement GitHub du job de déploiement (claim sub du jeton OIDC)"
  type        = string
  default     = "production"
}

variable "name" {
  description = "Préfixe des noms des ressources de prod (identique à la variable name de infra/prod)"
  type        = string
  default     = "rateflow"
}

locals {
  arn_prefix = "arn:aws:%s:${var.aws_region}:${data.aws_caller_identity.current.account_id}"
  ecs        = format(local.arn_prefix, "ecs")
  cluster    = "${local.ecs}:cluster/${var.name}"
}

resource "aws_iam_openid_connect_provider" "github" {
  url            = "https://token.actions.githubusercontent.com"
  client_id_list = ["sts.amazonaws.com"]
  # Pas de thumbprint_list : AWS valide le certificat de GitHub par ses propres autorités
}

# Un job qui déclare un environnement reçoit le sub repo:<dépôt>:environment:<nom>, et non
# repo:<dépôt>:ref:refs/heads/main : la restriction à main est portée par l'environnement
# GitHub (règle de branche de déploiement), voir infra/README.md.
data "aws_iam_policy_document" "github_deploy_assume" {
  statement {
    actions = ["sts:AssumeRoleWithWebIdentity"]

    principals {
      type        = "Federated"
      identifiers = [aws_iam_openid_connect_provider.github.arn]
    }

    condition {
      test     = "StringEquals"
      variable = "token.actions.githubusercontent.com:aud"
      values   = ["sts.amazonaws.com"]
    }

    condition {
      test     = "StringEquals"
      variable = "token.actions.githubusercontent.com:sub"
      values   = ["repo:${var.github_repository}:environment:${var.github_environment}"]
    }
  }
}

resource "aws_iam_role" "github_deploy" {
  name                 = "${var.name}-github-deploy"
  description          = "Deploiement continu depuis GitHub Actions (OIDC)"
  assume_role_policy   = data.aws_iam_policy_document.github_deploy_assume.json
  max_session_duration = 3600
}

data "aws_iam_policy_document" "github_deploy" {
  # GetAuthorizationToken ne se restreint pas à une ressource
  statement {
    sid       = "EcrAuth"
    actions   = ["ecr:GetAuthorizationToken"]
    resources = ["*"]
  }

  statement {
    sid = "EcrPush"
    actions = [
      "ecr:BatchCheckLayerAvailability",
      "ecr:CompleteLayerUpload",
      "ecr:InitiateLayerUpload",
      "ecr:PutImage",
      "ecr:UploadLayerPart",
    ]
    resources = [for image in ["app", "web"] : "${format(local.arn_prefix, "ecr")}:repository/${var.name}-${image}"]
  }

  # Relance idempotente : le déploiement ne pousse pas un tag déjà présent (dépôts IMMUTABLE)
  statement {
    sid       = "EcrDescribeImages"
    actions   = ["ecr:DescribeImages"]
    resources = [for image in ["app", "web"] : "${format(local.arn_prefix, "ecr")}:repository/${var.name}-${image}"]
  }

  statement {
    sid       = "EcsService"
    actions   = ["ecs:DescribeServices", "ecs:UpdateService"]
    resources = ["${local.ecs}:service/${var.name}/${var.name}"]
  }

  # Ni l'une ni l'autre n'accepte de restriction par ressource
  statement {
    sid       = "EcsTaskDefinition"
    actions   = ["ecs:DescribeTaskDefinition", "ecs:RegisterTaskDefinition"]
    resources = ["*"]
  }

  # Tâche ponctuelle de migration : famille rateflow, sur le cluster rateflow uniquement
  statement {
    sid       = "EcsRunMigrations"
    actions   = ["ecs:RunTask"]
    resources = ["${local.ecs}:task-definition/${var.name}:*"]

    condition {
      test     = "ArnEquals"
      variable = "ecs:cluster"
      values   = [local.cluster]
    }
  }

  statement {
    sid       = "EcsDescribeTasks"
    actions   = ["ecs:DescribeTasks"]
    resources = ["${local.ecs}:task/${var.name}/*"]
  }

  # Lecture du nom DNS de l'ALB pour la vérification de /health ; pas de restriction par ressource
  statement {
    sid       = "AlbDescribe"
    actions   = ["elasticloadbalancing:DescribeLoadBalancers"]
    resources = ["*"]
  }

  # La nouvelle révision reprend les rôles d'exécution et de tâche, transmis à ECS seulement
  statement {
    sid     = "PassEcsRoles"
    actions = ["iam:PassRole"]
    resources = [
      for role in ["ecs-execution", "ecs-task"] :
      "arn:aws:iam::${data.aws_caller_identity.current.account_id}:role/${var.name}-${role}"
    ]

    condition {
      test     = "StringEquals"
      variable = "iam:PassedToService"
      values   = ["ecs-tasks.amazonaws.com"]
    }
  }
}

resource "aws_iam_role_policy" "github_deploy" {
  name   = "${var.name}-github-deploy"
  role   = aws_iam_role.github_deploy.id
  policy = data.aws_iam_policy_document.github_deploy.json
}

output "deploy_role_arn" {
  description = "ARN du rôle de déploiement, à reporter dans la variable GitHub AWS_DEPLOY_ROLE_ARN (environnement production)"
  value       = aws_iam_role.github_deploy.arn
}
