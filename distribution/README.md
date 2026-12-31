# Distribution mobile devMcp

Service autonome pour TouchDeck, désactivé par défaut. Aucun accès au MCP ni à la base SQL.
La page d’installation utilise du HTML sans JavaScript ni CDN pour éviter de communiquer les liens privés à des tiers.
Le stockage dérivé ne modifie aucun fichier source. Le minuteur lit les tickets complets toutes les 15 secondes.
Les cinq versions les plus récentes par plateforme restent disponibles. Les copies plus anciennes sont remplacées.
Un build remplacé en moins de 15 secondes peut échapper à la copie. Le ticket indique la fin du transfert, sans vérification du statut final du job.
La désactivation révoque les liens et conserve les copies privées. Une réactivation les rend de nouveau accessibles.

## Installation privée

Sur TouchDeck, la mise à jour installe automatiquement les unités, la dépendance système python3-aiohttp et la configuration pour le réseau ZeroTier prévu. Le premier déploiement peut demander deux cycles. Les consignes suivantes décrivent les paramètres et le mode manuel. Seule une activation explicite ouvre le pilote.

- Vérifier sur TouchDeck le propriétaire des fichiers .bin et .ticket et adapter User du service de copie si nécessaire.
  Le lecteur doit pouvoir lire les deux répertoires sources. Ne jamais rendre les fichiers sources publics.
- Prévoir Python 3.10+ avec aiohttp maintenu par la distribution. Tester depuis ce dossier avec python3 -m unittest -v.
- Créer un utilisateur système sans connexion devmcp-distribution avec son groupe homonyme.
  Créer /var/lib/devmcp-distribution en mode 2750, propriétaire du processus de copie, groupe devmcp-distribution.
- Mettre les deux adresses IPv4 ZeroTier vérifiées dans /etc/devmcp/distribution.env (root, 0600),
  ZT_BIND pour TouchDeck et ZT_PROXY pour aaPanel. Restreindre TCP 8787 à ce pair sur cette interface.
- Installer les trois unités dans /etc/systemd/system, recharger systemd puis activer devmcp-distribution.service et devmcp-publish.timer.
- Sous l’identité du processus de copie, lancer python3 publish.py enable PROJECT dans un terminal privé.
  Le PIN apparaît une fois. Les commandes rotate, disable, list et sync acceptent aussi le slug.
  Ne pas transmettre le PIN via les paramètres de job ou les journaux. Le journal du portail indique les requêtes de téléchargement, pas les installations.
- Dans aaPanel, créer ipa.archive.cowprod.net uniquement après validation DNS et émission TLS. Forcer HTTPS.
  Relayer / vers http://ZT_BIND:8787 sans cache et sans journaliser les paramètres des URL.
  Ne jamais cibler le port de gestion. Conserver Origin, Range et les cookies. Restreindre aussi les POST dans nginx.
- Tester hors ZT avec Safari sur un appareil enregistré, puis contrôler la révocation. Vérifier le profil Apple et le mode développeur selon la signature.
  Pour arrêter le portail, désactiver le proxy et les deux unités actives.

## Limites

Le quota de huit échecs en cinq minutes s’applique par projet dans un processus unique et repart à zéro au redémarrage.
Un PIN partagé ne permet pas de révoquer un seul testeur. Le service ne crée aucune inscription Apple.
Le projet devmcp expose les actions de gestion par socket UNIX privée pour
les projets ayant une IPA signée pour appareil avec un ticket correspondant,
les projets déjà configurés (même désactivés) et le pilote Nearby Places.
La découverte ne crée aucun fichier access.json et ne publie aucune version. Les actions enable et rotate acceptent un PIN choisi via MCP.
Voir [le contrat de distribution](../docs/IOS-BUILDS.md).
