# devMcp

MCP PHP générique servant de plan d’exécution contrôlé pour les projets Cowprod.

Le but est de permettre à ChatGPT de piloter les opérations de développement qui ne peuvent pas être réalisées par GitHub seul : builds locaux, tests, services et, dans les jalons suivants, matériel, série, flash et appareils Android.

## Créer un projet

Commencer par `project_plan` avec le nom seul ou les choix déjà connus. Cet outil en lecture seule renvoie les questions à poser ensemble. Demander la charte et la machine des sources si elles manquent. TouchDeck correspond à `local`. Proposer les agents compatibles du registre. À chaque réponse, transmettre de nouveau les choix connus. Quand le résultat est `ready`, présenter le récapitulatif puis, après accord, transmettre `create_arguments` à `project_create`.

| Type | Initialisation | Choix à compléter |
|---|---|---|
| html | Page statique dans public/ | Charte et machine |
| php | Socle PHP Cowprod | Charte et machine |
| node | server.js, package.json et page publique | Charte et machine |
| ios | Cordova et .devmcp/ios.json | Charte, machine et Team Apple |
| android | Cordova et .devmcp/android.json | Charte et machine |

Le choix de la machine reste explicite même avec un seul agent. Un projet mobile peut garder ses sources sur TouchDeck. TouchDeck compile Android localement si la capacité est activée. La signature iOS nécessite un Mac. La création locale ne provisionne aucun agent de compilation. Pour iOS, le nom unique de la Team ou son identifiant est résolu dans le dernier inventaire connu du Mac. Le contrôle final de signature reste effectué lors du build. Aucune compilation au moment de la création.

Exemple pour les clients qui utilisent directement le type historique `cordova` avec la charte par défaut du catalogue.

```json
{"project_id":"mon-app","project_type":"cordova","machine":"Mini","confirmation":"CREATE_PROJECT"}
```

Le cinquième champ facultatif `theme` permet de choisir une autre charte. Le type `cordova` initialise la coquille par défaut. Suivre avec `job_status` le provisionnement puis le job indiqué dans `result.data.theme_job.job_id`. Attendre les deux succès avant de compiler. La création ne lance aucune compilation.

Pour travailler sur le serveur, utiliser `machine=local`. Le type `php` utilise par défaut la révision locale du référentiel. Le type `generic` crée un projet sans modèle imposé. La description reprend par défaut l’identifiant du projet.

### Installer une charte sur un projet existant

1. Vérifier la révision du projet source de la charte et sa distribution générée dans `public/`. Une révision Git seule ne contient pas nécessairement les fichiers générés. Pour Quartz, la génération passe par `npm run build` dans le projet de charte.
2. Vérifier `theme_selection`, appeler `theme_select` si nécessaire puis `theme_install` avec le projet cible et le SHA complet de la charte.
3. Pour un workspace local, `theme_publish` versionne les ressources installées dans le dépôt applicatif avant une compilation distante. Pour un workspace hébergé sur Mac, suivre `job_status` puis vérifier le SHA installé avec `theme_selection`. Le Mac reçoit la distribution contrôlée et la conserve hors Git.
4. Cordova utilise la distribution dans sa copie de travail avant la préparation des ressources et des icônes. Une charte sélectionnée mais non installée bloque la préparation.

## Frontière de sécurité

devMcp n’expose pas de shell arbitraire. Une action est déclarée côté serveur pour un projet donné, avec un exécutable et des arguments structurés. Le modèle choisit une action autorisée ; il ne fournit jamais une ligne de commande libre.

Le cœur impose notamment :

- un workspace réel et borné par projet ;
- des actions nommées ;
- un exécutable absolu ;
- le refus des shells et lanceurs génériques ;
- aucun paramètre libre injecté dans argv ;
- un timeout serveur ;
- des lectures de sortie bornées ;
- des artefacts explicitement déclarés par action ;
- un audit JSONL sans stdout/stderr ni secret ;
- des jobs persistants exécutés par un worker séparé.

## Transports

### ChatGPT : Secure MCP Tunnel + STDIO

C'est le chemin recommandé.

ChatGPT → Secure MCP Tunnel → tunnel-client sur la VM → bin/devmcp.

Le serveur MCP n'a pas besoin d'être exposé sur Internet.

### Streamable HTTP local

public/index.php expose :

- /mcp : Streamable HTTP MCP ;
- /healthz : santé minimale.

Le template systemd écoute uniquement sur 127.0.0.1:8765. HTTP utilise FileSessionStore conformément aux exigences du SDK MCP PHP.

## Installation

Prérequis : PHP 8.3+, Composer.

1. Installer les dépendances avec Composer.
2. Copier config/global.example.php vers config/global.php et adapter les chemins locaux.
3. Démarrer bin/devmcp pour STDIO et bin/devmcp-worker pour les jobs.

En VM, la configuration doit rester hors du dépôt, typiquement /etc/devmcp/global.php.

Voir docs/DEPLOIEMENT-VM.md.

## Outils MCP

### Projets et actions

- project_list
- project_describe
- action_list
- action_describe
- action_run

### Jobs asynchrones

- action_start
- job_status
- job_output
- job_cancel

Pour les tâches de projet distantes, `job_status.queue` explique l’attente avant prise en charge.

- `PREPARING_SOURCE` indique que le serveur prépare les sources.
- `WAITING_FOR_AGENT` indique que la file attend une interrogation de l’agent. L’échéance `expires_at` est en UTC.
- `AGENT_BUSY` indique que le même agent exécute déjà `blocking_job_id`. Pendant cette occupation, `deadline_paused` vaut `true` et `expires_at` est temporairement nul.
- `QUEUE_EXPIRED_UNCLAIMED` signifie que la tâche a expiré avant toute prise en charge. La cause historique ne peut pas toujours être reconstituée.

La préparation, l’attente en file et l’exécution ont des échéances distinctes. À la fin du travail en cours, le serveur restitue uniquement le temps d’attente qui coïncide avec son exécution sur la même machine. Une confirmation tardive après expiration du bail ne couvre que la période allant jusqu’au dernier signe d’activité. La file conserve son ordre et les tâches déjà expirées restent terminales. Le canal de mise à jour de l’agent fonctionne indépendamment.

### Artefacts

- artifact_list
- artifact_get

artifact_get lit les fichiers par morceaux base64 bornés. Un artefact doit être déclaré à l’avance dans l’action et rester physiquement dans le workspace du projet.

### Audit

- audit_tail

Voir docs/CONCEPTION.md, docs/DECISIONS.md et docs/AVANCEMENT.md.
