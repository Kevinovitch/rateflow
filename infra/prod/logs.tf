# Un groupe de journaux par conteneur de la tâche ; rétention courte (environnement de démo).

resource "aws_cloudwatch_log_group" "main" {
  for_each = toset(["app", "web"])

  name              = "/ecs/${var.name}/${each.key}"
  retention_in_days = 7
}
