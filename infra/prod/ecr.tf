# Un dépôt par image de production (docker/prod/Dockerfile, ADR 0005), poussées par make prod-push.

resource "aws_ecr_repository" "main" {
  for_each = toset(["app", "web"])

  name                 = "${var.name}-${each.key}"
  image_tag_mutability = "IMMUTABLE"
  # Destroy propre entre deux démos, même avec des images présentes
  force_delete = true

  image_scanning_configuration {
    scan_on_push = true
  }
}

resource "aws_ecr_lifecycle_policy" "main" {
  for_each = aws_ecr_repository.main

  repository = each.value.name
  policy = jsonencode({
    rules = [{
      rulePriority = 1
      description  = "Garder les 10 dernières images"
      selection = {
        tagStatus   = "any"
        countType   = "imageCountMoreThan"
        countNumber = 10
      }
      action = {
        type = "expire"
      }
    }]
  })
}
