# Changelog
## Non publié

## Version 0.11.0 (06/12/2026)

- Les widgets LocalThings s’affichent dans les Designs Jeedom, sur ordinateur comme sur mobile.
- Climatiseurs : la vitesse de ventilation dispose de son propre sélecteur sur les modèles compatibles, y compris les cartes ARTIK. Les modes de fonctionnement identiques ne sont plus proposés en double. Les anciennes commandes restent disponibles pour les scénarios.
- Après un changement de bail DHCP, LocalThings vérifie l’identité et les états de l’appareil avant de mettre à jour son adresse. Sur les PAC compatibles, il réutilise l’association OwnerPSK existante et vérifie les zones annoncées, sans nouvelle sauvegarde du téléphone.

## Version 0.10.4 (06/12/2026)

- Un appareil acceptant le PSK n’est plus considéré comme incompatible avec les certificats. Quand aucune clé OwnerPSK n’est installée, le plugin tente désormais le certificat par défaut ; le carrier PSK ne sert plus que d’indice. Il retente automatiquement les échecs DTLS transitoires (`errno=111`, timeout) jusqu’à trois fois, pour ne pas faire recommencer l’ajout à la main. Le chemin PSK reste réservé aux appareils pour lesquels le certificat est refusé de façon définitive ou une clé est installée ; la lecture des états avant création est conservée.

## Version 0.10.3 (05/12/2026)

- Un délai d’attente du démon est désormais distingué d’une réponse IPC interrompue. Ces incidents ne font plus passer à tort un appareil hors ligne et ne modifient plus sa cadence de reconnexion ; le résultat d’une commande sans réponse reste non confirmé, sans rejeu automatique.
- Les commandes déjà en attente passent avant le polling planifié, qui cède la main entre deux appareils. Les limites d’attente restent bornées et les requêtes expirées avant traitement ne sont pas exécutées.

## Version 0.10.2 (04/12/2026)

- Lorsqu’un équipement OwnerPSK ne répond plus sur son port DTLS mémorisé et que la découverte habituelle ne retrouve aucun nouveau port, un repli ciblé peut retrouver le service via son point d’entrée. Le nouveau port n’est retenu qu’après authentification avec la clé existante, contrôle d’identité et lecture des états ; les connexions par certificat et les commandes d’action conservent leur fonctionnement actuel.

## Version 0.10.1 (03/12/2026)

- Après la fusion des traductions demandées par une préparation de release autorisée, l’automatisation attend la réussite de la CI du commit exact puis relance explicitement l’évaluation de publication. Les traductions incomplètes, un commit devenu obsolète ou une CI en échec continuent de bloquer la publication.
- Le widget réfrigérateur arrondit les valeurs affichées selon le pas du curseur, distingue les consignes et les portes de chaque compartiment et privilégie les températures explicitement identifiées dans sa synthèse, sans supprimer les commandes ni les mesures secondaires.
- Les listes de fonctions techniques du réfrigérateur ne créent plus un faux choix de mode chauffage/climatisation. Les commandes déjà installées ne peuvent plus envoyer ces fonctions comme modes ; les véritables choix de zone flexible et de vacances restent disponibles lorsqu’ils sont annoncés par l’appareil.
- La liste des commandes peut être filtrée simultanément par ID, nom et type, y compris après l’ajout ou la modification d’une ligne.
- Les relevés de routine réussis sur une session maintenue passent en debug ; les commandes, nouvelles connexions et diagnostics restent visibles. Une coupure n’émet un avertissement qu’au troisième échec consécutif, une seule fois jusqu’au retour de la communication.
- Le widget PAC EHS affiche la puissance instantanée et la température extérieure dans ses mesures principales lorsque ces informations sont disponibles.

## Version 0.10.0 (03/12/2026)

- Les actions des PAC derrière une passerelle EHS conservent le chemin de leur sous-équipement, y compris avec des commandes déjà installées et après une écriture. Les anciennes commandes d’alimentation utilisent la ressource Samsung pilotable lorsqu’elle est annoncée par la PAC, sans recréer les commandes ni modifier leurs identifiants.
- Les écritures utilisent de nouveau `POST`, y compris pour les PAC EHS, conformément à la méthode réellement émise par le client de référence. Les consignes EHS conservent le type annoncé par l’appareil : nombre pour les PAC MIM-H04EN, texte décimal pour les modèles qui renvoient du texte. Cette adaptation s’applique aux commandes déjà installées ; sans valeur de référence, le format texte historique est conservé. Les valeurs non numériques ou non finies sont rejetées avant conversion ; les formats des autres familles restent inchangés. Aucun basculement automatique de méthode ne rejoue une commande refusée ou à l’issue incertaine.
- Un acquittement CoAP contenant un refus explicite de l’appareil (`controlResponse.result=false`) est signalé immédiatement avec son code de refus, sans attendre une vérification qui pourrait annoncer à tort un succès si la valeur était déjà présente. La connexion reste utilisable et la commande n’est pas rejouée.
- Le démon transmet intégralement ses réponses IPC même si la socket n’accepte qu’une partie des données, avec une attente bornée et sans rejouer la commande. Les erreurs de taille ou d’encodage restent rattachées à la bonne requête ; les erreurs de polling indiquent désormais leur fichier et leur ligne pour faciliter le diagnostic. Une échéance dépassée pendant le traitement n’est plus déclarée réessayable, car l’action peut déjà avoir été appliquée ; seules les requêtes expirées avant leur traitement restent réessayables.

## Version 0.9.4 (28/11/2026)

- La méthode d’écriture CoAP est désormais choisie selon la famille de l’équipement : les appareils Samsung historiques, notamment les lave-linge, conservent `POST`, tandis que les ressources EHS documentées utilisent `PUT`. Aucun repli automatique n’est effectué après un timeout afin d’éviter une double commande ambiguë.

## Version 0.9.3 (27/11/2026)

- Les écritures Samsung utilisent désormais la méthode CoAP `PUT` attendue par les ressources opérationnelles, au lieu de `POST`. Pour une PAC derrière une passerelle EHS, l’écriture conserve le chemin préfixé par son UUID et n’est plus rejouée dans l’espace de la passerelle parente. Les consignes EHS utilisent également le format texte attendu par le firmware.
- Les passerelles EHS qui annoncent les lectures sous un chemin préfixé par UUID mais refusent l’écriture à cet emplacement retentent désormais uniquement après un refus explicite `4.04 Not Found`, sur l’URI canonique annoncée. Les timeouts et les réponses ambiguës ne sont jamais rejoués.
- Sur les installations EHS, la commande d’alimentation privilégie la ressource Samsung `/power/vs/0` réellement pilotable ; la ressource générique `/power/0`, qui pouvait acquitter une commande sans l’appliquer, reste disponible en information seulement.
- Lorsque la passerelle et plusieurs PAC renvoient exactement le même nom, les nouveaux équipements reçoivent automatiquement un numéro distinct. Le widget réfrigérateur affiche ses quatre températures/consignes sur deux colonnes, avec deux lignes de libellé et des icônes différentes pour la température mesurée et la consigne.

## Version 0.9.2 (24/11/2026)

- Une mise à jour ne peut plus laisser tourner en mémoire une ancienne version du démon : sa version est publiée dans le heartbeat, un démon obsolète est arrêté avant redémarrage et l’arrêt est forcé via le mécanisme du core Jeedom s’il reste bloqué dans un échange DTLS. Cela garantit que les correctifs `Nano`, `Quiet` et listes autorisées deviennent réellement actifs après la mise à jour.
- L’import OwnerPSK depuis une sauvegarde iPhone retente désormais une négociation DTLS interrompue avec une association et un port source neufs, sans nécessiter de sélectionner d’abord une autre entrée OCF ; les refus explicites d’identité ou de clé restent définitifs et ne sont pas rejoués.
- Les passerelles EHS comme le MIM-H04EN qui renvoient une liste de liens au lieu des représentations dans `/<UUID>/device/0` sont relues ressource par ressource sur la même session. Les commandes atteignent ainsi réellement la PAC au lieu d’échouer avant l’écriture.
- Les équipements EHS sont reconnus à partir de plusieurs ressources métier concordantes. Les zones 1 et 2, l’ECS et les modes chauffage/climatisation utilisent des libellés explicites ; les métadonnées techniques de température ne créent plus de commandes et les consignes désactivées ou dotées de bornes sentinelles ne produisent plus de curseur inutilisable.
- Un premier timeout OwnerPSK transitoire (`ownerpsk_connect_timeout`, lecture ou RPC) ne fait plus immédiatement passer un équipement jusque-là joignable hors ligne ; une seconde tentative consécutive confirme la coupure et conserve le backoff existant.
- Les libellés des commandes du widget peuvent désormais tenir sur deux lignes au lieu d’être systématiquement tronqués par des points de suspension.

## Version 0.9.1 (20/11/2026)

- Les modes de confort personnalisés restent exécutables après les resynchronisations. Le mode courant `Quiet` est ajouté nativement à la liste même si l’appareil omet de l’annoncer, et `Nano` utilise la ressource WindFree dédiée lorsqu’elle est disponible afin d’éviter le refus CoAP.

## Version 0.9.0 (19/11/2026)

- Un appareil dont l’adresse IP change (bail DHCP) n’est plus marqué mort : le plugin le retrouve sur le réseau grâce à son identifiant authentifié `di` et met à jour son adresse automatiquement, sans toucher aux commandes ni aux personnalisations.
- Les ressources et sous-équipements apparus après une mise à jour du firmware ou une reconnexion sont ajoutés progressivement lors d’un rafraîchissement d’inventaire périodique, sans écraser les noms, unités et bornes personnalisés.
- Le diagnostic de certificat affiche les autorités racines acceptées par l’appareil en cas de refus `unknown_ca`, afin de distinguer un appareil PSK-only d’un appareil attendant une autre autorité que celle fournie par le plugin.
- La puissance instantanée n’affiche plus de valeur aberrante en veille (par exemple 65278 W) : ces sentinelles sont ramenées à 0, les valeurs réelles restant inchangées.
- L’import depuis une sauvegarde iPhone propose une aide contextuelle pour obtenir une clé utilisable : sauvegarde du téléphone d’origine, sauvegarde chiffrée, fichier à extraire et recette de ré-appairage lorsqu’aucune clé n’est exploitable.
- Les téléviseurs, barres de son et moniteurs Samsung sont reconnus comme familles d’appareils à part entière, avec leurs commandes média (volume, mode sonore, lecture, réglages audio) ; les lumières, ventilateurs, thermostats et aspirateurs connectés sont également identifiés au lieu de rester génériques.
- Tout appareil OCF, même d’un modèle non répertorié, voit ses ressources exposées traduites en commandes ; les ressources que le plugin ne sait pas encore modéliser sont signalées dans le diagnostic pour faciliter leur prise en charge.
- Les appareils anciens de la famille pré-DTLS (pont 8888, certains FlexDry et dongles) sont détectés et lus en **lecture seule** via un transport dédié, avec rafraîchissement périodique et identité stable fondée sur le numéro de série (pas de doublon si l’IP change), sans perturber les appareils DTLS existants. Ce transport nécessite un hôte dont la bibliothèque SSL autorise encore TLS 1.0 ; un message clair l’indique sinon. Le pilotage (commandes) de ces appareils legacy n’est pas encore porté. Le jeton d’appareil est conservé dans un coffre privé (hors configuration visible), comme les clés OwnerPSK.
- Un appareil qui n’expose aucune interface locale (ni DTLS, ni 8888) est désormais identifié comme pilotable uniquement via le cloud SmartThings, avec un message explicite au lieu d’un échec ambigu.
- Une documentation d’acquisition de clé par famille d’appareil (lave-linge, réfrigérateur peer, TV/Frame, média, moniteur, legacy) est fournie.
- Un badge sous « Port DTLS » indique le type de connexion de l’équipement (DTLS, legacy 8888, CoAP public, ou ni DTLS ni 8888 ni CoAP) ; ce type est aussi compté dans le diagnostic communauté.
- Un changement d’adresse IP (bail DHCP) ne crée plus d’équipement en doublon : l’équipement existant est retrouvé par son identité stable (numéro de série ou identifiant authentifié `di`) avant toute création, en réutilisant la recherche par configuration du core Jeedom.

## Version 0.8.8 (19/11/2026)

- Découverte plus fiable des appareils qui partagent une même adresse IP (Family Hub, climatiseurs à pile OCF co-localisée) : le plugin interroge aussi le multicast OCF et retient l’équipement dont l’identifiant authentifié correspond, au lieu de risquer de lire la mauvaise pile. L’identifiant `di` authentifié est conservé séparément de l’adresse et du port, et un endpoint retrouvé dont l’identité diffère est ignoré.
- Les clés OwnerPSK de type « peer » (Frame TV, RF23, soundbars) sont acceptées à l’import même lorsque le propriétaire déclaré reste Samsung, dès lors que l’identité de l’appareil, son état opérationnel et les lectures métier sont vérifiés ; le profil (owner ou peer) est enregistré.
- Un appareil hors ligne ou endormi n’est plus repoussé jusqu’à 30 minutes : la cadence de reconnexion est plafonnée à 2 minutes avant de reprendre la cadence configurée. Le port DTLS historique 5684 n’est essayé qu’en dernier recours.
- Import OwnerPSK plus fiable sur les lave-linge et sèche-linge PSK : le transport ouvre une association fraîche (port source éphémère, socket non connectée qui épingle le port de réponse réel) et retente une fois après re-découverte du port annoncé en cas de timeout, au lieu d’échouer sur un port périmé ou une association résiduelle.
- La découverte prouve le transport PSK avec une sonde à clé jetable avant de tenter un handshake certificat complet (qui pouvait bloquer les appareils PSK-only), puis propose l’import OwnerPSK ; le diagnostic de reconnexion classe correctement les timeouts OwnerPSK.

## Version 0.8.7 (18/11/2026)

- Correction d’une régression de la vérification OwnerPSK qui quittait la lecture RPC avant la réponse différée du moteur DTLS et finissait systématiquement par `ownerpsk_rpc_timeout`.
- Les réglages susceptibles d’être abandonnés par un lave-linge ou sèche-linge sont refusés avant envoi lorsqu’un cycle est actif ou en pause ; les commandes de démarrage, pause, arrêt et les contrôles booléens restent disponibles. Le widget grise ces réglages et affiche un avis explicite.
- Après un refus, les listes et curseurs du widget reviennent immédiatement à la valeur courante de l’information liée.
- Les anciennes unités générées `°C`, `°F`, `tr/min` et `rpm` sont retirées lors de la migration d’une information de réglage vers le type texte, sans modifier les unités personnalisées.

## Version 0.8.6 (17/11/2026)

- La vérification OwnerPSK utilise désormais un port source déterministe réellement initialisé et fournit un code de diagnostic non sensible dans l’interface et les journaux en cas d’échec de session.
- Le widget des réfrigérateurs peut afficher simultanément les températures et les portes des compartiments réfrigérateur et congélateur, avec des libellés distincts.
- Les commandes refusent les valeurs absentes des listes annoncées par l’appareil, conservent leur identifiant lors d’un relevé partiel et stabilisent le type des informations liées à une liste. La fin différée est bornée et utilise le format `HH:MM:SS`.
- Après une commande, le plugin relit l’état complet de l’appareil, refuse un succès impossible à vérifier et conserve la session lors d’une erreur de valeur. Les échecs de transport utilisent la même cadence de reconnexion que les rafraîchissements.
- Les personnalisations de nom, d’unité et de bornes ne sont plus écrasées à chaque relevé. Le widget reste réactif après un nouveau rendu, atténue les durées inactives et conserve les états secondaires dans la page d’informations.
- Le démon ignore les requêtes IPC déjà expirées, respecte le mode de démarrage automatique et est redémarré après une mise à jour pour charger le nouveau code.

## Version 0.8.5 (16/11/2026)

- Les credentials OwnerPSK dont l’UUID propriétaire binaire contient un octet nul sont maintenant importables et utilisables. Le transport OpenSSL limité aux identités terminées par zéro est remplacé sur ce chemin par un moteur DTLS à longueur explicite, sans exposer les clés dans les arguments ni les journaux.
- Import du fichier `oic_svr_db_client.dat` depuis la sauvegarde iPhone : l’analyse reste séparée de la vérification, l’import s’effectue par lots de 20 appareils maximum et les lignes répertoriées ne sont supprimées qu’après une découverte réussie ; une erreur de découverte ne bloque pas la nouvelle tentative.

- Les credentials OwnerPSK dont l’UUID propriétaire binaire contient un octet nul sont maintenant importables et utilisables. Le transport OpenSSL limité aux identités terminées par zéro est remplacé sur ce chemin par un moteur DTLS à longueur explicite, sans exposer les clés dans les arguments ni les journaux.

## Version 0.8.4 (16/11/2026)

- L’import iPhone distingue maintenant les credentials PSK réellement détectés des clés utilisables et indique, sans exposer les secrets, pourquoi une entrée est ignorée : UUID invalide, identité propriétaire incompatible avec le transport DTLS, clé absente ou format non pris en charge.
- Le widget des réfrigérateurs affiche séparément les états des portes du congélateur et du réfrigérateur lorsqu’ils sont tous les deux remontés par l’appareil. Le classement des commandes du widget repose désormais sur leur clé sémantique stable plutôt que sur leur nom visible, qui peut être renommé dans Jeedom.

## Version 0.8.3 (15/11/2026)

- Le panneau OwnerPSK peut maintenant analyser directement le fichier SmartThings iPhone `oic_svr_db_client.dat`, afficher les clés PSK et les UUID trouvés, puis vérifier et ajouter les appareils sélectionnés sans conserver le fichier ni exposer les secrets dans les logs. Pour un équipement déjà connu, la vérification réutilise son port DTLS mémorisé, y compris lorsqu’il est absent des ports standards de découverte.

## Version 0.8.2 (14/11/2026)

- Les modes avancés des climatiseurs Samsung sont maintenant exposés avec des libellés clairs : Quiet, WindFree, WindFree Sleep, mode nuit tropicale, réinitialisation et seuil d’alerte du filtre, ainsi que les commandes de volume. Les valeurs et traductions ajoutées manuellement dans une commande select sont désormais conservées lors des pollings et resynchronisations.

## Version 0.8.1 (12/11/2026)
- Après un timeout CoAP sur une session DTLS maintenue, le plugin abandonne le repli OCF sur cette session et passe directement à sa tentative unique de reconnexion.
- Les journaux distinguent désormais ce repli pendant un rafraîchissement de celui effectué pendant une découverte.

## Version 0.8.0 (08/11/2026)
- Le brouillon Community inclut un diagnostic technique propre au plugin, agrégé et sans identifiants ni secrets, sans connexion aux appareils.

- Le bouton Community est harmonisé et placé dans un bloc distinct à droite des actions de gestion, sur la même ligne lorsque la largeur le permet.

## Version 0.7.5 (07/11/2026)

- La récupération OwnerPSK accepte désormais les clés de 16 ou 32 octets, soit 32 ou 64 caractères hexadécimaux, comme dans l’implémentation de référence.
- Après un échec de handshake DTLS (`unknown_ca` ou timeout), l’interface propose directement l’import d’une credential OwnerPSK déjà provisionnée et explique la vérification réseau à effectuer.
- Lorsqu’un port DTLS mémorisé devient obsolète, le plugin redécouvre automatiquement le port annoncé publiquement par l’appareil avant de retenter la lecture.
- Les ressources OCF préfixées par un UUID sont désormais matérialisées comme sous-équipements Jeedom distincts, lus et commandés sur la même session DTLS persistante.
- Les équipements EHS exposés par une passerelle MIM-H04EN reçoivent un mapping dédié pour la température extérieure, la puissance instantanée, les compteurs d’énergie, la chaleur produite, l’appoint électrique et la vanne trois voies.
- La documentation précise que Jeedom doit se trouver sur le même réseau local que l’appareil, sans bridge Docker opaque ; un réseau `macvlan` sur le même sous-réseau est recommandé si Jeedom s’exécute en conteneur.

## Version 0.7.4 (06/11/2026)

- La cadence de reconnexion accélérée démarre désormais dès le premier échec d’un appareil précédemment en ligne, au lieu d’attendre d’abord tout l’intervalle hors ligne configuré.
- Ajout d’un accès Community avec aperçu et diagnostic facultatif limité à des compteurs non sensibles.


## Version 0.7.3 (03/11/2026)

- Lorsqu’un appareil est hors ligne, les tentatives automatiques sont désormais rapprochées selon une cadence progressive bornée (30 s, 1 min, 2 min, 5 min, 10 min, 15 min, 20 min, 25 min, 30 min) avant de reprendre l’intervalle hors ligne configuré. Le compteur se remet à zéro dès qu’une lecture réussit.

## Version 0.7.2 (02/11/2026)

- Lorsqu’un appareil est hors ligne, la renégociation DTLS de secours ne propage plus le message d’erreur « Connexion DTLS refusée » : l’erreur initiale (CoAP/OCF) est conservée et le détail OpenSSL passe en debug. En cas d’échec de la reconnexion immédiate, une sonde DTLS sans état depuis un port source éphémère journalise maintenant si le service répond, refuse ou reste silencieux, afin d’orienter le diagnostic entre une association de session possiblement bloquée et un service indisponible.

## Version 0.7.1 (30/10/2026)

- La page Santé lit désormais l’état du démon PHP réel au lieu de l’ancienne tâche cron de rafraîchissement, ce qui évite d’afficher « Démon arrêté » alors qu’il fonctionne.

## Version 0.7.0 (30/10/2026)

- Un démon PHP unique détient désormais toutes les sessions DTLS et reçoit les rafraîchissements et commandes par une socket Unix privée ; un refresh manuel ou une commande ne peut plus invalider la session du polling.
- La session DTLS reste ouverte et est réutilisée par les rafraîchissements et les commandes tant qu’elle répond ; une lecture échouée sur une session maintenue provoque une seule renégociation, tandis qu’un POST n’est jamais rejoué automatiquement.
- La découverte suspend explicitement le propriétaire DTLS, ferme ses sessions puis lui rend la main à la fin ou après expiration du bail.
- Les transports OpenSSL et OwnerPSK ferment explicitement leur session DTLS avant de terminer, et le mode OwnerPSK expose désormais correctement son état et son port source.
- La fermeture d’un processus OpenSSL déjà terminé ne fait plus échouer le cron ou le démon avec une erreur `proc_close()`.
- L’état du démon distingue maintenant un processus occupé d’un processus arrêté grâce au verrou, à la socket et au heartbeat ; une lecture DTLS longue ne déclenche plus de relancements concurrents ni de faux messages « ne répond pas après son lancement ».
- Les listes de cycles ne sont plus fabriquées à partir du descripteur binaire Samsung `supportedOptions` : seules les valeurs explicitement annoncées par `editCourseList` deviennent pilotables, ce qui évite les POST acquittés mais ignorés comme `Course_DA`.
- Pendant une découverte, l’action devient immédiatement « Arrêter la découverte » en rouge et permet d’interrompre le traitement en cours.
- Les cartes des équipements affichent une infobulle condensée avec la connectivité, le type d’appareil et l’adresse IP/port.

## Version 0.6.1 (23/10/2026)
- Correction d'une reconnexion DTLS intempestive : lorsqu'une lecture de
  `/device/0` échoue, la session DTLS existante est réutilisée pour lire
  `/oic/res` et les ressources individuelles, au lieu d'ouvrir une nouvelle
  session qui déclenchait un second handshake refusé par certains appareils
  Samsung (ex. sèche-linge).
- La fermeture de session DTLS envoie désormais un `close_notify` avant de
  terminer le processus OpenSSL, pour que l'appareil libère la peer sans
  attendre un timeout d'inactivité qui peut durer plusieurs minutes.
- Une réponse CoAP complète présente dans le tampon de réception est rendue
  avant de signaler l'échec de la session DTLS, au lieu d'être abandonnée.

## Version 0.6.0 (21/10/2026)

- Ajout des températures et consignes multi-zones Samsung publiées par la
  ressource `/temperatures/vs/0`, avec des libellés adaptés aux compartiments.
- Utilisation des options de programme réellement supportées par l’appareil,
  conservation de leur ordre et écriture du tableau Samsung attendu.
- Conversion de la consommation d’eau cumulée en litres et migration des
  commandes existantes qui appliquaient encore une division par 1 000.
- Ajout du réordonnancement par glisser-déposer des commandes et des valeurs des
  listes de sélection dans la configuration des équipements.
- Amélioration des libellés des modes Réfrigérateur et Congélateur.

## Version 0.5.0 (16/10/2026)
- Modernisation des pages de configuration et de santé, avec styles dédiés, présentation responsive et infobulles compatibles avec l’interface Jeedom.
- Réorganisation de la documentation, ajout de captures d’écran et déclaration des liens de documentation et de changelog pour les canaux stable et bêta.
- Mise en place d’une CI complète : syntaxes PHP et frontend, PHPStan avec le core Jeedom épinglé, validation Jeedom et i18n, audit des dépendances et détection des secrets.
- Fiabilisation des lectures OCF multi-blocs et de la gestion des ressources après l’exécution d’une commande.
- Correction des variables potentiellement indéfinies détectées par PHPStan dans le diagnostic OCF et le traitement des commandes.

## Version 0.4.25 (03/10/2026)
- Une découverte peut désormais attendre jusqu’à six minutes lorsqu’un autre échange utilise déjà le même port UDP source, afin de ne plus interrompre les longues lectures OCF.
- Les journaux distinguent l’attente normale d’un port occupé d’une impossibilité d’utiliser le verrou système.

## Version 0.4.24 (29/09/2026)
- Consigne numérique visible sur les curseurs dashboard/mobile, mise à jour pendant le déplacement et par le retour d’état, sans envoi de commande supplémentaire.
- Un seul sélecteur de mode principal pour les clims exposant /mode/0 et /mode/vs/0 ; les commandes restent disponibles aux scénarios. Correction de la valeur courante du mode standard.
- Correction de Spi : « Ionisation (SPI) » remplace « Mode intelligent ». Libellé de mode stable sans suffixe de collision de nom.
- Journal dédié localthings_ownerpsk pour le diagnostic PAC, sans désactiver les autres équipements.

## Version 0.4.23 (29/09/2026)
- Diagnostic OwnerPSK depuis la découverte : état OCF et sonde PSK sans prise de propriété.
- Import d’une clé existante, vérifiée sur une nouvelle session PSK avant enregistrement privé et utilisation en découverte, rafraîchissement et pilotage.
- Transport DTLS PSK par tube privé (Python 3/libssl), sans secret dans les arguments, l’environnement ou les journaux. Vérification de l’UUID à chaque connexion.
- Calcul OwnerPSK constructeur testé pour OTM 2/65282. L’autorisation Samsung et la transaction OTM du MIM-H04EN restent indisponibles : aucune association automatique ni écriture de sécurité.

## Version 0.4.22 (29/09/2026)
- Comparaison des certificats sans équipement créé : détection préalable du port DTLS, sous verrou.
- Seule une lecture protégée 2.05 est autorisée ; les refus CoAP et les erreurs réseau ne sont plus présentés comme des identités acceptées ou refusées.
- Repli de lecture authentifiée via /oic/res et les ressources individuelles dans une nouvelle session quand /device/0 échoue. Aucun équipement créé sur les seules métadonnées.
- Correction de l’attribution du MIM-H04EN : boîtier Wi-Fi de la PAC EHS.
- Version du diagnostic synchronisée et message d’erreur affiché sans balises HTML.
- Les unités techniques de température/humidité ne remplacent plus les mesures dans le widget.
- Les réglages de climatisation conservent leurs noms distincts au lieu du libellé générique Mode.

## Version 0.4.21 (28/09/2026)
- Nouveau diagnostic comparatif des certificats, depuis la barre de découverte
  de la page du plugin. Il essaie le profil AC14K_M, un profil autosigné
  conforme à la recette par défaut de SmartThings-Local, et une session sans
  identité cliente, puis lit une ressource protégée pour chaque profil.
- Chaque profil est essayé avec les suites serveur ECDSA et RSA.
- Le classement des refus CoAP et des erreurs réseau est corrigé en 0.4.22.
- Une feuille autosignée est désormais générée par appareil et validée contre
  sa propre clé : la validation exigeait jusqu'ici une signature de l'autorité
  installée, ce qui était impossible à satisfaire.
- Essai en lecture seule : aucun reset, aucun changement de propriétaire,
  aucune écriture OCF. Le journal ne contient ni certificat, ni clé, ni UUID.
- Le diagnostic partage le verrou de session avec la découverte et la page.
- Le transport accepte une chaîne client absente lorsque le profil l'exige,
  sans que l'absence devienne silencieuse en production.

## Version 0.4.20 (28/09/2026)
- Les modèles Samsung EHS sont reconnus
  avant le type générique `oic.d.airconditioner` : profil « Pompe à chaleur EHS ».
- Le modèle enregistré reste utilisable pour le classement pendant les
  rafraîchissements sans relecture de l’identité. Les profils PRAC restent
  classés comme climatiseurs ; les suffixes du modèle ne servent pas au typage.
- Cette correction du profil ne modifie pas les droits d’accès OCF.
- Attribution précisée par l’utilisateur : les logs du 26 et du 28 septembre
  concernent le kit Wi-Fi MIM-H04EN de la PAC (attribution corrigée en 0.4.22). Une ressource `controllerstatus.ehs` ne suffit pas
  à classer un kit Wi-Fi comme PAC ni à conclure sur sa compatibilité.

## Version 0.4.19 (27/09/2026)
- Un seul essai par endpoint DTLS prouvé : un échec du repli sans certificat
  ne relance plus le même certificat refusé ni les diagnostics publics.
- Les lectures CoAP sont espacées entre ressources et retransmises avec le même
  MID, le même token et les mêmes octets. Les réponses multi-blocs sont vérifiées
  par ETag ; un refus sur un bloc suivant reste signalé comme tel.
- La découverte en lecture seule dispose de 240 secondes et peut parcourir
  jusqu’à 128 ressources, avec 4,5 secondes par lecture permettant une retransmission.
  Le rafraîchissement courant conserve un budget de 25 secondes.
- Conservation des informations supplémentaires non sensibles lorsqu’au moins
  un état de fonctionnement est reconnu ; toutes les commandes restent en lecture seule.
- Les erreurs distinguent refus, lectures en échec et inventaire partiel.
  Le diagnostic d’association est conservé après l’échec des lectures et
  explique le besoin d’une identité autorisée sur les appareils déjà associés.
- Le parcours d’autorisation constructeur/OwnerPSK décrit pour les WD53
  ne constitue pas une procédure validée pour la PAC AE080BXYDGG. Aucun
  transfert de propriété automatique ni contournement des refus CoAP.

## Version 0.4.18 (24/09/2026)
- Sélection du service DTLS d'après le port source réel de la réponse, conformément
  au fonctionnement des piles OCF Samsung : une requête adressée à `5684` peut être
  servie depuis le port éphémère `4915x` de l'appareil.
- Déduplication des réponses reçues depuis un même endpoint. Un appareil joignable
  à la fois par `5684` et par son port éphémère n'est plus rejeté à tort comme
  ambigu ; le sèche-linge, le réfrigérateur et la table de cuisson observés sont
  ainsi dirigés respectivement vers leur véritable endpoint.
- Les diagnostics distinguent désormais le port ciblé du **port source** retenu.
  Une ambiguïté n'est conservée que si plusieurs ports sources distincts répondent.
- Correction de l'ordre de repli lorsqu'un port préféré doit précéder plusieurs
  endpoints réellement distincts.

## Version 0.4.17 (19/09/2026)
- Correction d’une création abusive en lecture seule : les ressources réseau,
  points d’accès et auto-maintenance ne suffisent plus à valider un équipement.
  Une représentation de fonctionnement reconnue est nécessaire.
- Recherche prioritaire des ressources de fonctionnement annoncées ; limite
  portée de 40 à 96 lectures individuelles, avec budget temporel de 25 secondes.
- Bilan des refus CoAP 4.01/4.03, échecs et ressources non testées. Les détails
  par ressource passent en Debug avec types OCF et références anonymisées,
  sans corps de réponse ni liste des réseaux Wi-Fi.
- Le modèle affiché est séparé des métadonnées suffixées par une barre verticale.
- La PAC AE080BXYDGG accepte DTLS sans certificat client mais refuse encore la
  majorité des lectures. Le pilotage reste désactivé ; aucune réassociation automatique.

## Version 0.4.16 (19/09/2026)
- Après une connexion DTLS sans certificat client réussie, la découverte poursuit
  la lecture des états : `/device/0`, puis les ressources annoncées individuellement
  si nécessaire, avec délais et nombre de requêtes limités.
- Création en **lecture seule** lorsqu’au moins un état exploitable est reçu,
  avec mémorisation du mode de connexion pour les rafraîchissements. La seule
  lecture du répertoire ou des métadonnées ne suffit pas à créer un équipement.
- Accès indiqué dans la fiche équipement ; aucune action de pilotage générée
  dans ce mode. Les anciennes actions sont masquées et leur exécution refusée,
  sans supprimer les références des scénarios.
- Logs du nombre de représentations et d’états reçus, des codes CoAP et des
  échecs de lecture, sans afficher le contenu des réponses métier.
- Vérification du certificat serveur conservée ; aucun reset, changement
  d’association ou transfert de propriété. Lecture réelle de la PAC AE080BXYDGG
  encore à valider avec les prochains logs utilisateur.

## Version 0.4.15 (18/09/2026)
- Après un refus du certificat client (`unknown_ca`), la découverte tente
  automatiquement une session DTLS sans identité cliente, avec vérification de
  la chaîne du certificat serveur et paramètres cryptographiques Samsung.
- Ce mode expérimental autorise uniquement les lectures GET et les ACK. Le
  transport refuse les écritures ; il ne modifie pas l'association SmartThings.
- Recherche des ressources `x.com.samsung.provisioninginfo` annoncées par OCF,
  sur le canal public puis, si la connexion réussit, sur le canal sécurisé.
  Aucun chemin de provisioning propre à un autre modèle n'est imposé.
- Journalisation des capacités `0x4000` et `0x8000`, de la présence et du format
  du nonce, de l'autorisation supplémentaire et de l'état OCF. Les valeurs du
  nonce, les identifiants et les clés ne sont pas journalisés.
- Étapes, échecs et bilan regroupés dans les logs `[OCF sans certificat]` et
  `[OCF provisioning]`, avec délais bornés et arrêt par le bouton de découverte.
- Renforcement de la corrélation des réponses CoAP sécurisées : une requête
  renvoyée ou une réponse ne correspondant pas au token/MID attendu est ignorée.
- Le transfert de propriété et l'installation d'OwnerPSK ne sont pas activés.
  Une session de diagnostic réussie ne crée pas à elle seule un équipement
  pilotable. La compatibilité de la PAC AE080BXYDGG reste à valider sur appareil.

## Version 0.4.14 (18/09/2026)
- Correction du diagnostic OCF public : un code de requête comme `0.01` (GET)
  n'est plus accepté comme une réponse, même lorsque le token correspond.
  Les messages concernés ne sont ni acquittés ni utilisés pour fixer le port
  distant ; l'attente d'une réponse valide continue dans le délai prévu.
- Ajout de compteurs de messages sans code de réponse et d'échos strictement
  identiques à la requête envoyée, sans journalisation du contenu des paquets.
- Validation de la structure des acquittements vides avant leur prise en compte.
- Cette correction ne résout pas le refus du certificat client `unknown_ca`
  observé sur la PAC Samsung AE080BXYDGG.

## Version 0.4.13 (17/09/2026)
- Découverte des ports DTLS annoncés par `/oic/res` sur UDP `5683`, y compris
  hors de la plage habituelle. Seules les adresses IPv4 correspondant à l'appareil
  interrogé sont retenues ; les endpoints IPv6 non pris en charge sont signalés.
- Correction des lectures OCF publiques lorsque la réponse arrive d'un autre
  port UDP : corrélation CoAP et maintien du même pair pour les blocs suivants.
- Sondage parallèle des ports par un ClientHello initial, retransmis à
  l'identique si nécessaire. Le sondage s'arrête à la première réponse DTLS valide
  sans renvoyer le cookie ni présenter de certificat client.
- Authentification limitée au port sélectionné après le sondage. Plusieurs
  réponses sans préférence connue ni endpoint annoncé unique donnent un résultat
  ambigu, au lieu de choisir arbitrairement le premier port.
- Diagnostic distinguant l'absence de réponse, la détection DTLS, le refus du
  certificat et l'accès aux ressources. Les lectures publiques indiquent leur
  étape et leurs compteurs, sans exposer les identifiants OCF ou les clés.
- Le refus `unknown_ca` reste un blocage d'authentification : cette version
  n'ajoute pas le transfert de propriété OCF ni OwnerPSK, et ne garantit pas
  encore la prise en charge de la PAC Samsung AE080BXYDGG.

## Version 0.4.12 (17/09/2026)
- Après un refus du certificat client (`unknown_ca`), lecture automatique des
  ressources OCF publiques `/oic/sec/doxm`, `/oic/sec/pstat` et `/oic/p` sur UDP
  `5683`, avec délai limité et prise en charge des réponses fragmentées.
- Journalisation limitée aux méthodes de transfert de propriété annoncées,
  types de credentials, états OCF, modèle et versions. Aucun UUID, propriétaire,
  nonce, numéro de série ou contenu de clé n'est repris dans ce diagnostic.
- Ce diagnostic ne modifie ni l'association SmartThings ni la configuration de
  l'appareil. Il ne résout pas à lui seul l'authentification de la PAC Samsung.

## Version 0.4.11 (16/09/2026)
- État et paramètres de découverte transférés vers le cache Jeedom, avec
  expiration, protection contre les démarrages concurrents et récupération des
  tâches interrompues. Suppression de l'utilisation des fichiers de découverte
  dans `/tmp`.
- Bouton **Découverte en cours** animé, reprise du suivi au chargement de la
  page et arrêt après confirmation. L'annulation ferme les échanges du worker
  et conserve les appareils déjà ajoutés.
- Diagnostic explicite du certificat client refusé par l'appareil (`unknown_ca`,
  alerte 48), conservé dans le bilan final au lieu du dernier timeout rencontré.
- Rétablissement du transport OpenSSL direct pour les ports `49152-49160`.
  Le relais ajouté en 0.4.10 est réservé au port `5684`, concerné par le
  changement de port de réponse observé sur la PAC Samsung.
- Réduction du délai de négociation par port à 2 secondes pendant la découverte
  réseau ; **Ajouter par IP** conserve 5 secondes par port. L'adresse en cours
  d'analyse apparaît dans la progression.
- Isolation des erreurs PHP de rendu des widgets LocalThings : affichage d'un
  message de remplacement et journalisation de l'équipement, du fichier et de
  la ligne. Une erreur PHP de la tâche de découverte est également journalisée
  et termine son état de progression.

## Version 0.4.10 (15/09/2026)
- Gestion automatique des appareils qui répondent à la négociation DTLS depuis
  un autre port UDP, notamment après un contact sur `5684`. Le port source local
  et la vérification des certificats sont conservés. Le port de réponse est
  détecté à chaque connexion, sans être enregistré comme port de découverte.
- Diagnostic intégré à **Découvrir** et **Ajouter par IP** : première réponse,
  changement de port, bilan des datagrammes et étape en échec dans le journal
  `localthings`, sans commande à exécuter sur Jeedom ni nouvelle dépendance.
- La compatibilité complète de la PAC Samsung concernée reste à confirmer sur
  l'appareil : la correction du transport ne garantit pas l'authentification
  ni la présence des ressources LocalThings.

## Version 0.4.9 (11/09/2026)
- Ajout du port UDP `5684` à la découverte automatique et à l’ajout manuel,
  en complément des ports `49152-49160`.
- Mise à jour des messages de découverte et de la documentation des ports
  pris en charge.

## Version 0.4.8 (22/08/2026)
- Prise en compte du niveau de log Jeedom par le démon persistant sans
  redémarrage manuel, grâce au rechargement de la configuration à chaque
  passage de la boucle de rafraîchissement.
- Protection du répertoire privé `data/` contre les accès HTTP tout en
  maintenant les certificats et clés DTLS hors du dépôt Git.
- Correction de l’unité des timestamps de relevé énergétique : les commandes
  sont conservées comme valeurs Unix, sans unité de consommation.
- Suppression des doublons d’état, de temps restant et de progression lorsque
  l’appareil publie simultanément les ressources opérationnelles propriétaire
  et OCF standard.

## Version 0.4.7 (19/08/2026)
- Ajout d’une PHPDoc complète sur les classes, méthodes et fonctions PHP afin
  d’expliciter les contrats internes, les formats échangés et les effets de bord.
- Allègement du rafraîchissement courant : les ressources OCF d’identité ne
  sont plus relues à chaque passage et restent réservées à la découverte.
- Validation prioritaire du certificat TLS de la passerelle Samsung, avec
  repli journalisé sans validation pour les installations incompatibles.
- Verrouillage du bundle communautaire sur une révision et une empreinte
  SHA-256 connues, et validation des feuilles clientes contre l’autorité active.
- Validation du mappeur sur les 81 fixtures publiques du projet LocalThings,
  avec prise en charge des familles Air Monitor, EHS et table de cuisson gaz.
- Extraction lisible des mesures PM10, PM2,5, PM1, CO₂ et qualité de l’air
  contenues dans les tableaux de capteurs Samsung.
- Ajout des commandes connues des pompes à chaleur EHS : consignes de
  température, eau chaude sanitaire, modes, absence et mise en sourdine.
- Amélioration des libellés des commandes EHS et du mode Ne pas déranger des
  analyseurs d’air afin de conserver une présentation compréhensible.
- Contrôles Santé étendus à PHP CLI, cURL, OpenSSL, `proc_open` et `exec`.
- Ajout d’une validation GitHub PHP, JSON, Bash, cohérence de version et
  absence de fichiers système indésirables dans les livraisons.

## Version 0.4.6 (16/08/2026)
- Séparation du rafraîchissement automatique en deux intervalles : un pour
  les appareils en ligne et un pour les appareils hors ligne.
- Sélection dynamique de la cadence pour chaque équipement selon le résultat
  de sa dernière communication, avec retour automatique à la cadence en ligne
  dès que l'appareil répond à nouveau.
- Migration de l'ancien `poll_interval` vers le nouvel intervalle en ligne ;
  l'intervalle hors ligne est initialisé à 5 minutes afin de limiter les
  tentatives inutiles.
- Affichage des deux cadences effectives dans la page Santé.
- Normalisation des textes PHP et JavaScript selon les mécanismes de
  traduction du core Jeedom.
- Correction du nom des équipements dans la page Santé et présentation des
  alarmes Samsung sous forme d’un résumé lisible dans l’onglet Entretien.
- État hors ligne fiable sur les widgets : valeurs de fonctionnement masquées,
  commandes grisées et bloquées côté serveur jusqu’au prochain rafraîchissement.
- Renommage de « Départ différé » en « Fin différée » sans modifier son
  identifiant Jeedom, et amélioration visuelle du curseur natif Jeedom.
- Suppression des doublons autour des curseurs, de l’historique et des mises à
  jour de commandes au profit des mécanismes fournis par le core Jeedom.

## Version 0.4.5 (15/08/2026)
- Harmonisation de la page de configuration avec les autres plugins Jeedom :
  branche, source, version installée et accès directs à la documentation, au
  changelog et au Community.
- Remplacement du champ de découverte réseau par la saisie CIDR multiligne
  utilisée dans le plugin Tasmota, sans changer la clé `discovery_networks`.
- Mise en évidence des paramètres modifiés tant que la configuration n'a pas
  été enregistrée, au moyen de `printPluginConfiguration()`.
- Conservation locale de la suite de tests pour le développement, avec
  exclusion complète du dossier `tests/` du dépôt Git.
- Décodage des alarmes Samsung reçues sous forme de JSON : les entrées
  inactives sont ignorées et chaque alarme active affiche son type traduit
  ainsi que son heure de déclenchement dans l'onglet Entretien.
- Animation et coloration du temps restant lorsqu'un appareil fonctionne,
  avec mise en évidence de sa progression.
- Affichage distinct des alertes de lessive et d'adoucissant, sans générer de
  commande d'écriture lorsque le firmware ne fournit qu'un état en lecture.
- Ajout d'une barre de progression aux commandes d'information numériques
  exprimées en pourcentage, synchronisée avec le widget natif de la commande.
- Ajout de l'intervalle de rafraîchissement de 10 secondes au moyen d'une
  tâche cron Jeedom en mode démon, tout en conservant les intervalles en
  minutes existants.

## Version 0.4.4 (15/08/2026)
- Correction des actions Samsung : suppression de la relecture prématurée qui
  pouvait provoquer le retour immédiat à l'ancienne valeur, puis vérification
  unique après la fenêtre de stabilisation de l'appareil.
- Remplacement de l'intervalle libre par une liste d'intervalles de
  rafraîchissement prédéfinis, de 1 minute à 1 jour.
- Détection des numéros de série Samsung factices composés uniquement de
  `F` ou de `0`, avec utilisation de l'identifiant OCF standard et migration
  de l'équipement existant sans doublon.
- Présentation des paires d'actions On/Off sous forme d'un interrupteur unique,
  synchronisé avec la commande d'information associée.
- Refonte de la page Santé avec les contrôles globaux et l'état détaillé de
  chaque équipement, dans une présentation commune aux plugins Jeedom.
- Ajout d'un test de communication DTLS depuis la configuration de
  l'équipement et depuis la page Santé.
- Normalisation complète des unités annoncées par les appareils et inférence
  des unités Jeedom usuelles lorsqu'elles sont absentes.
- Traduction des noms et des valeurs techniques Samsung lors de la génération
  des commandes, avec compléments anglais, allemand et espagnol.
- Exclusion des tests des archives installées dans Jeedom.

## Version 0.4.3 (15/08/2026)
- Ouverture de l'historique Jeedom au clic sur les informations numériques
  historisées.
- Remplacement du contenu brut de la page Informations par une sélection de
  données secondaires pertinentes, sans doublon avec les autres pages.

## Version 0.4.2 (15/08/2026)
- Alignement des icônes de santé et de rafraîchissement du bandeau
  `.widget-name` sur les widgets SmartThings.
- Remplacement des liens d'onglets par des boutons ciblés afin d'éviter tout
  déplacement de la page du dashboard.
- Ajout des pictogrammes de programme, température, rinçages, essorage et
  Bubble Soak issus du widget SmartThings.
- Interprétation des données d'entretien du lave-linge : alerte de nettoyage
  tambour, seuil et nombre de lavages depuis le dernier nettoyage.
- Simplification de la consommation aux valeurs utiles, conversion en kWh et
  neutralisation des puissances négatives non exploitables.

## Version 0.4.1 (15/08/2026)
- Remplacement du bandeau LocalThings par le bandeau natif Jeedom
  `.widget-name`.
- Allègement de la page principale à trois états utiles au maximum, aux
  réglages actionnables et aux commandes principales de l'appareil.
- Répartition des données secondaires dans des pages Entretien, Consommation
  et Informations basées sur les onglets déjà fournis par Jeedom.
- Simplification des libellés d'état et de consommation générés par le
  mappeur.

## Version 0.4.0 (15/08/2026)
- Ajout d’un widget LocalThings adaptatif pour le dashboard et l’affichage
  mobile, avec une présentation et une organisation propres à chaque famille
  d’appareils.
- Ajout du choix entre le widget du core Jeedom et le widget LocalThings dans
  la configuration de chaque équipement.
- Organisation des commandes natives Jeedom en état, programme et options,
  actions, mesures et informations complémentaires.
- Ajout du contrôle local de l’option Add Wash lorsqu’elle est annoncée comme
  modifiable par l’appareil.

## Version 0.3.0 (15/08/2026)
- Ajout d’une commande action `Rafraîchir` sur chaque équipement.
- Ajout des sélecteurs locaux de température de lavage, vitesse d’essorage et
  nombre de rinçages selon les valeurs réellement annoncées par l’appareil.
- Ajout du choix de cycle depuis `editCourseList`, avec traduction des tables
  Samsung connues sans exposer de cycles absents de la machine.
- Correction des états binaires textuels, des unités d’énergie et de la vitesse
  d’essorage.
- Suppression ciblée des doublons Samsung lorsque la ressource OCF standard est
  disponible.

## Version 0.2.1 (15/08/2026)
- Exploration exhaustive des ports UDP `49152-49160` lors d’un ajout manuel.
- Prise en compte des appareils présents dans la table ARP même lorsqu’ils
  ignorent les requêtes ping.
- Journalisation détaillée de la tâche PHP, des ports essayés, du handshake
  DTLS, des échanges CoAP et du décodage CBOR.
- Ajout de diagnostics OpenSSL exploitables sans exposer les certificats ni
  les clés privées.

## Version 0.2.0 (15/08/2026)
- Remplacement intégral du service externe par des classes PHP.
- Ajout des codecs CBOR et CoAP et du client DTLS piloté par OpenSSL.
- Découverte réseau asynchrone au moyen d'une tâche PHP CLI.
- Gestion des certificats, lectures et commandes directement depuis Jeedom.
- Suppression de l'environnement virtuel et de toutes les dépendances
  applicatives externes.

## Version 0.1.0 (14/08/2026)
- Première version du plugin LocalThings.
- Découverte IPv4 asynchrone et ajout manuel par adresse.
- Sessions locales CoAP sur DTLS et génération du profil de certificat
  Samsung.
- Création automatique des informations et actions Jeedom depuis le registre
  de capacités LocalThings.
- Gestion des sous-appareils, du verrou Smart Control et des diagnostics.
