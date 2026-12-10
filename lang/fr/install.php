<?php

return [
  'install' => 'Installation',
  'step' => 'Étape',
  'settings' => [
    'title' => 'Paramètres',
    'client_id' => 'ID client',
    'client_secret' => 'Secret client',
    'hosting_name' => 'Nom de la société',
    'connect' => 'Continuer',
    'oauth_title' => 'Compte CLIENTXCMS (facultatif)',
    'locales' => 'Langues',
    'infolicense' => 'Lier votre compte permet d\'installer les extensions du marketplace et de recevoir les mises à jour automatiques. Laissez vide pour l\'ignorer : vous pourrez le faire plus tard depuis Paramètres > Licence. <a href=":link" target="_blank" class="underline">Récupérer vos identifiants gratuitement.</a>',
    'migrationwarning' => 'Attention : la base de données n\'a pas été migrée. Veuillez exécuter "php artisan migrate --force --seed" pour migrer la base de données.',
    'detecteddomain' => 'Domaine détecté : :domain. Assurez-vous que le domaine correspond exactement à celui de votre licence (y compris le sous-domaine le cas échéant).',
    'eula' => 'En consultant cette page, vous acceptez les termes de la licence CLIENTXCMS disponible sur clientxcms.com/eula.',
  ],
  'setup_secret' => [
    'label' => 'Code de mise en service',
    'help' => 'Pour l\'afficher, lancez « php artisan clientxcms:install-secret » dans le dossier de CLIENTXCMS sur votre serveur.',
    'invalid' => 'Ce code de mise en service est incorrect.',
    'command' => 'Code de mise en service à saisir sur la première page de l\'installation :',
    'already_installed' => 'CLIENTXCMS est déjà installé : aucun code de mise en service n\'est nécessaire.',
    'unreadable' => 'Le code de mise en service n\'a pas pu être créé ou lu : vérifiez que le serveur web et l\'utilisateur de la console peuvent tous deux lire et écrire dans le dossier storage de CLIENTXCMS.',
  ],
  'register' => [
    'title' => 'Inscription',
    'btn' => 'Créer le compte',
    'telemetry' => 'Envoyer des données de télémétrie anonymisées. Cela nous aide à améliorer le CMS et à corriger les bugs. Vous pouvez désactiver cette option plus tard dans les paramètres.',
  ],
  'summary' => [
    'title' => 'Résumé',
    'btn' => 'Terminer',
  ],
  'submit' => 'Envoyer',
  'password' => 'Mot de passe',
  'firstname' => 'Prénom',
  'lastname' => 'Nom de famille',
  'email' => 'E-mail',
  'password_confirmation' => 'Confirmation du mot de passe',
  'authentication' => 'Authentification',
  'extensions' => 'Extensions',
  'departmentsseeder' => [
    'general' => [
      'name' => 'Général',
      'description' => 'Département général',
    ],
    'billing' => [
      'name' => 'Facturation',
      'description' => 'Département de la facturation',
    ],
    'technical' => [
      'name' => 'Technique',
      'description' => 'Département technique',
    ],
    'sales' => [
      'name' => 'Commercial',
      'description' => 'Département commercial',
    ],
  ],
  'security_questions' => [
    'pet_name' => 'Quel est le nom de votre premier animal de compagnie ?',
    'birth_city' => 'Dans quelle ville êtes-vous né(e) ?',
    'mother_maiden_name' => 'Quel est le nom de jeune fille de votre mère ?',
    'first_school' => 'Quel est le nom de votre première école ?',
    'favorite_movie' => 'Quel est votre film préféré ?',
    'childhood_nickname' => 'Quel était votre surnom d\'enfance ?',
  ],
];
