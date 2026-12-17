# Contrôle des jobs distants macOS

## Contrôle et états

- `job_cancel` : un job `queued` est directement `cancelled`. Un job `claimed` reste `claimed` avec `cancel_requested=true` jusqu'à confirmation de l'agent.
- Compatibilité SQL : le statut public `cancelled` est persisté comme `state=failed` et `result_json.cancelled=true` ; aucune modification de l'ENUM existant n'est nécessaire.
- La file `control` passe par le point d'entrée authentifié déjà existant `/v1/agent/job-poll`. Elle ne dépend pas du verrou `poll.lock`.
- Le LaunchAgent `net.cowprod.devmcp.control` fonctionne toutes les 30 secondes. Il gère les arrêts demandés, les jobs dont le bail a expiré depuis 10 minutes supplémentaires et les demandes `agent_update`.
- L'agent marque le job et son PID dans `state/active-project-job.json`. Le contrôleur vérifie le PID, son heure de lancement, le propriétaire, le script exact et le chemin de configuration avant de signaler son arbre de processus.
- Après arrêt confirmé, l'agent envoie `project-stop-ack` ; le serveur passe en `cancelled` ou `expired`. Les accusés de réception locaux survivent à une coupure réseau.
- Un job déjà `claimed` ne peut plus être repris automatiquement par un autre exécuteur : pas de deuxième build concurrent après un heartbeat perdu.
- Les mises à jour ont leur propre voie de traitement et un délai d'attente de 24 h. Le programme d'installation configure le contrôleur avant d'essayer le verrou du worker.

## Récupération ponctuelle d'un ancien agent non instrumenté

Il faut d'abord demander `job_cancel` sur l'identifiant exact du build depuis devMCP. Sur le compte utilisateur du Mac (sans `sudo`), utiliser ensuite **au plus deux commandes** :

```sh
BASE="$HOME/Library/Application Support/devMcp"; /opt/homebrew/bin/php "$BASE/active/bin/update-agent-macos.php" "$BASE/config.php"
```

```sh
BASE="$HOME/Library/Application Support/devMcp"; /opt/homebrew/bin/php "$BASE/active/bin/recover-macos-agent.php" "$BASE/config.php" JOB_ID_32_HEX
```

Le second programme vérifie sur le serveur que ce job précis est en cours d'annulation, vérifie le processus local enregistré sous le même compte, arrête ses descendants et exige un accusé de réception central. Il refuse de terminer un processus non vérifié ou un job différent.

**Ne pas utiliser ce mode de récupération à l'aveugle.** Le premier agent historique ne disposait pas encore du marqueur de job permettant une vérification automatique. Les versions récentes utilisent le superviseur sans commande manuelle.

## Limites

- Le contrôleur de processus installé dans ce lot concerne les agents macOS. Les API centrales `job_cancel` et les états de job sont communs ; un équivalent Linux devra utiliser le superviseur Linux.
- Le serveur ne considère pas l'arrêt effectif avant réception d'un accusé de l'agent authentifié.
- Un arrêt reçu pendant la finalisation d'un job peut courir avec son résultat. Un résultat déjà finalisé est préservé.
- Le journal partiel et les étapes de build sont fournis par la télémétrie des builds déployée dans la révision précédente.
