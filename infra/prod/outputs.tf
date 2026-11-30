output "alb_url" {
  description = "URL publique de l'application (HTTP)"
  value       = "http://${aws_lb.main.dns_name}"
}

output "ecr_repository_urls" {
  description = "URL des dépôts ECR, par image"
  value       = { for key, repository in aws_ecr_repository.main : key => repository.repository_url }
}

output "ecs_cluster_name" {
  description = "Nom du cluster ECS"
  value       = aws_ecs_cluster.main.name
}

output "ecs_service_name" {
  description = "Nom du service ECS"
  value       = aws_ecs_service.main.name
}
