variable "aws_region" {
  description = "Région AWS de l'environnement"
  type        = string
  default     = "eu-west-3"
}

variable "name" {
  description = "Préfixe des noms de ressources"
  type        = string
  default     = "rateflow"
}

variable "vpc_cidr" {
  description = "Bloc CIDR du VPC (/16)"
  type        = string
  default     = "10.0.0.0/16"
}

variable "image_tag" {
  description = "Tag des images rateflow-app et rateflow-web à déployer (SHA git court poussé par make prod-push)"
  type        = string

  validation {
    condition     = can(regex("^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$", var.image_tag))
    error_message = "image_tag doit être un tag Docker valide."
  }
}

variable "desired_count" {
  description = "Nombre de tâches du service ECS (0 tant que les images ne sont pas poussées)"
  type        = number
  default     = 1

  validation {
    condition     = var.desired_count >= 0
    error_message = "desired_count doit être positif ou nul."
  }
}
