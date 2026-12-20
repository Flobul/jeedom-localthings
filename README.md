# LocalThings pour Jeedom

[![Licence](https://img.shields.io/badge/Licence-GPL--3.0-blue?style=flat-square)](https://github.com/Flobul/jeedom-localthings/blob/HEAD/LICENSE)
[![Langage](https://img.shields.io/badge/Langage-PHP-informational?style=flat-square)](https://github.com/Flobul/jeedom-localthings)
[![Dernière mise à jour](https://img.shields.io/badge/Derniere_mise_a_jour-03/10/2026-brightgreen?style=flat-square)](https://github.com/Flobul/jeedom-localthings/commits)
[![Tickets ouverts](https://img.shields.io/badge/Tickets_ouverts-0-brightgreen?style=flat-square)](https://github.com/Flobul/jeedom-localthings/issues)
[![Demandes de fusion ouvertes](https://img.shields.io/badge/Demandes_de_fusion_ouvertes-0-brightgreen?style=flat-square)](https://github.com/Flobul/jeedom-localthings/pulls)

Plugin Jeedom de contrôle local des appareils Samsung compatibles avec
LocalThings. Les échanges se font directement sur le réseau local en
CoAP sur DTLS, sans appel à l'API SmartThings pour lire les états ou envoyer
les commandes.

> Le plugin est une première implémentation. Le mappeur est exercé sur les
> captures amont, mais chaque famille d'appareils devra encore être validée
> sur du matériel réel.

## Architecture

- Les codecs CBOR et CoAP, la découverte, les certificats, le mapping des
  ressources et les requêtes sont implémentés en PHP.
- Les crons Jeedom lisent périodiquement les appareils, sur le même principe
  que le plugin SmartThings. Une action ouvre une session locale, écrit sa
  valeur puis relit l'état.
- Les ressources OCF d'identité sont interrogées pendant la découverte. Les
  rafraîchissements courants relisent uniquement l'état `/device/0` et
  réutilisent les métadonnées stables déjà enregistrées dans Jeedom.
- PHP ne proposant pas de transport `dtls://`, le plugin pilote
  `openssl s_client` par `proc_open`. OpenSSL assure uniquement le chiffrement
  DTLS ; aucun service local intermédiaire n'est démarré.
- La découverte réseau s'exécute dans une tâche PHP CLI asynchrone afin de ne
  pas bloquer l'interface Jeedom.

## Installation

Prérequis : Jeedom 4.4 ou plus récent, Debian 12, PHP CLI et OpenSSL avec
DTLS 1.2.

1. Installez les dépendances depuis la page du plugin.
2. Ouvrez la configuration de LocalThings.
3. Installez le bundle communautaire ou fournissez manuellement la chaîne PEM
   et sa clé privée.
4. Renseignez les réseaux CIDR à analyser si le sous-réseau `/24` de l'adresse
   interne Jeedom ne convient pas.
5. Cliquez sur **Découvrir**.

La découverte ajoute un équipement Jeedom par appareil. Le client PHP lit les
ressources réellement exposées et crée les commandes `info` et `action`
correspondantes. Une adresse peut aussi être analysée manuellement.

Pendant une recherche, le bouton affiche **Découverte en cours** avec une icône
animée, y compris après rechargement de la page. Cliquez dessus pour demander
l'arrêt : une confirmation s'affiche, puis le bouton indique **Arrêt en cours…**
jusqu'à la fermeture de la tâche. Les appareils déjà ajoutés sont conservés.
L'ajout par IP est indisponible tant qu'une recherche est active.

L'état et les paramètres de découverte sont conservés dans le cache Jeedom,
sans fichiers `discovery-status.json` ou `discovery-job-*.json` gérés dans `/tmp`.
Un verrou vide dans le répertoire privé `data/` empêche les démarrages simultanés.

## Après un changement d’adresse IP

Un redémarrage ne lance pas de recherche complète. Si un rafraîchissement échoue,
LocalThings recherche l’identité OCF déjà enregistrée sur le réseau local. La nouvelle
adresse doit appartenir aux réseaux configurés. Elle n’est enregistrée qu’après
confirmation de l’identité et lecture des états. Les zones d’une PAC sont relues
séparément sur la même connexion.

Si le réseau bloque le multicast ou si l’appareil ne publie pas son identité,
le suivi automatique peut échouer. Lancez **Découvrir** ou **Ajouter par IP** sans
supprimer l’équipement. Une réservation DHCP reste utile, notamment entre VLAN.

## Si un appareil n'est pas découvert

Renseignez son adresse dans **Adresse IPv4 de l’appareil**, puis cliquez sur
**Ajouter par IP** et attendez la fin de la recherche. Le plugin teste les ports
pris en charge et adapte automatiquement la connexion si l'appareil répond
depuis un autre port. Aucune commande à saisir et aucun outil supplémentaire
à installer.

Le relais est réservé au port `5684`. Les ports `49152-49160` et les ports
dynamiques annoncés utilisent le transport OpenSSL direct. La découverte commence
par lire les ports annoncés par l'appareil sur UDP `5683`, puis sonde les ports candidats en parallèle. Ce
sondage s'arrête au premier message DTLS, sans renvoyer de cookie ni présenter
un certificat. Une seule connexion authentifiée est ensuite tentée, avec un
délai de 2 secondes en découverte réseau ou 5 secondes pour **Ajouter par IP**.
Le plugin ouvre la session sur le port source réel de la réponse : certains
firmwares répondent depuis leur endpoint éphémère même lorsque la requête vise
`5684`. Plusieurs chemins menant au même port source sont dédupliqués ; seuls
plusieurs ports sources réellement distincts restent ambigus. L'adresse en cours
d'analyse apparaît dans la progression.

Si l'ajout échoue, transmettez le journal **localthings** depuis la configuration
du plugin. Avec le niveau de log **Info** ou **Debug**, il contient les ports
testés, la première réponse reçue, un éventuel changement de port, le résultat
de la négociation sécurisée et l'étape en échec. Les cookies DTLS et les clés
privées ne sont pas inclus dans ces nouveaux diagnostics.

Une réponse réseau ne suffit pas à garantir la compatibilité : l'appareil doit
aussi accepter les certificats du plugin et exposer les ressources attendues.

Si le diagnostic indique **certificat client refusé par l’appareil (unknown_ca)**,
la communication atteint l'appareil, mais celui-ci refuse le profil
d'authentification présenté par Jeedom. Le bilan conserve cette cause ; le plugin ne
poursuit pas les tentatives d'authentification sur tous les autres ports. Relancer la recherche ou désactiver la
vérification du certificat serveur ne résout pas ce refus. La prise en charge
d'un autre profil d'authentification doit être étudiée pour le modèle concerné.

En cas d’échec, le plugin lit automatiquement trois ressources OCF publiques
sur le port `5683`. Les lignes **[OCF public]** du journal indiquent les méthodes
annoncées, l'état OCF et, si accessibles, le modèle et ses versions. Les lectures
sont limitées à deux secondes par ressource ; un accès refusé ou une absence de
réponse sont également signalés. Aucune commande manuelle n'est nécessaire.
Ce diagnostic ne modifie pas l'association SmartThings et n'extrait aucune clé.
Les réponses venant d'un autre port UDP sont acceptées après corrélation CoAP ;
les blocs suivants restent liés au même pair. Le journal indique si l'échec
survient à la réception, à la corrélation, à l'assemblage ou au décodage.

Depuis la version **0.4.15**, un refus `unknown_ca` déclenche aussi une tentative
expérimentale **sans certificat client**, tout en vérifiant le certificat serveur.
Les lignes **[OCF sans certificat]** indiquent si cette connexion réussit, quelles
lectures sont autorisées et l'état de sécurité obtenu. Les lignes
**[OCF provisioning]** recherchent les méthodes de confirmation annoncées par
l'appareil ; le nonce n'est jamais affiché.

Pour tester : mettez le plugin à jour, utilisez **Ajouter par IP** et transmettez
le journal **localthings** complet, depuis le début jusqu'au bilan de découverte.
Le niveau **Info** suffit pour ces nouvelles étapes. Aucune commande ni dépendance
supplémentaire n'est nécessaire. La tentative s'arrête avec la découverte.

Ce mode ne fait que des lectures : aucun reset ni changement de propriétaire.
Depuis **0.4.16**, si cette connexion réussit, le plugin tente aussi de lire les
états de l’appareil. Lorsqu’il obtient des états exploitables, il crée l’équipement
**en lecture seule** et conserve ce mode pour les rafraîchissements. La fiche
équipement indique cet accès ; les commandes de pilotage restent désactivées.

Les lignes **[OCF lecture seule]** indiquent le nombre de ressources lues et
les réponses obtenues, sans leur contenu. Si seul le répertoire ou les informations
générales sont accessibles, aucun équipement n’est créé. La lecture réelle de
la PAC AE080BXYDGG reste à confirmer sur appareil.

Le [document OCF-PKI de SmartThings-Local](https://github.com/QuiteYellow/SmartThings-Local/blob/main/docs/ocf-pki-laundry.md)
décrit aussi une authentification OwnerPSK validée sur certains lave-linge.
L'autorisation préalable propre au modèle n'est pas un parcours public pris en
charge. LocalThings n'implémente pas ce transfert de propriété ni OwnerPSK :
la détection de la PAC AE080BXYDGG ne signifie donc pas encore qu'elle peut
être ajoutée et pilotée. La découverte LocalThings reste limitée à IPv4.

### Diagnostic comparatif des certificats (0.4.21)

La page du plugin propose **Comparer les certificats** pour une adresse IPv4.
Le diagnostic essaie plusieurs profils de certificat client, chacun dans sa
propre session DTLS, puis lit une ressource protégée :

- `Certificat signé AC14K_M` : le profil utilisé par le plugin jusqu'ici ;
- `Certificat autosigné` : la feuille porte l'identifiant Samsung et s'engage
  elle-même, sans autorité. C'est la recette par défaut de SmartThings-Local,
  dont les appareils testés autorisent l'identité portée par le sujet sans
  valider le signataire ;
- `Aucune identité cliente` : la référence, qui établit si l'appareil accepte
  une session sans certificat.

Les suites ECDSA et RSA correspondent à l'identité du serveur ; elles ne
contraignent pas le type de clé du certificat client. Une lecture protégée
`2.05` confirme l'accès à cette ressource. `4.01` et `4.03` sont des refus
d'accès, `4.04` une ressource absente. Aucun de ces codes ne prouve à lui seul
que l'identité est reconnue. Un échec réseau ne constitue pas un refus de certificat.

L'essai est **en lecture seule** : aucun reset, aucun changement de
propriétaire, aucune écriture OCF, aucune clé dérivée. Le journal ne contient ni
certificat, ni clé, ni UUID d'appareil. Le diagnostic partage le verrou de session
avec la découverte, puisqu'un appareil n'accepte qu'un client DTLS actif.

Pour l'exécuter : saisir l'adresse dans la barre de découverte de la page du
plugin, cliquer sur **Comparer les certificats**, puis transmettre le journal
**localthings**. Le port est détecté avant chaque comparaison, y compris sans
équipement enregistré. Le port enregistré sert de préférence si plusieurs répondent.
Le réseau du client n'est pas accessible depuis l'environnement de développement.

### Attente des échanges simultanés (0.4.25)

Une découverte attend maintenant jusqu'à six minutes lorsqu'un autre échange
utilise le même port UDP source. Certaines lectures OCF peuvent durer quatre
minutes ; l'ancien délai d'une minute les faisait échouer à tort. Le journal
indique le port occupé et le temps attendu. Une impossibilité d'utiliser le
verrou système produit une erreur distincte, sans attente inutile.

### Corrections climatiseurs et diagnostic PAC (0.4.24)

Le widget affiche la consigne pendant le déplacement du curseur et suit le retour
d’état. Un seul mode principal est affiché si les ressources standard et Samsung
du même circuit existent ; les commandes restent accessibles aux scénarios.
`Spi` est nommé **Ionisation (SPI)**, conformément à la terminologie Samsung,
et non « Mode intelligent ». `AirMonitoring` reste une option de surveillance
de l’air annoncée par le firmware ; sa présence ne démontre pas que le modèle
possède un capteur de qualité de l’air ni que cette fonction est effective.

Le diagnostic OwnerPSK écrit dans **localthings_ownerpsk** : les autres équipements
peuvent rester activés. Pour le MIM-H04EN testé le 29 septembre, `owned:true`,
`isop:true`, OTM `65282` et `hello_verify_request` confirment une réponse réseau
et un appareil déjà associé. Ils ne démontrent pas une authentification PSK ni
une fenêtre de transfert autorisée. La création de sa clé reste non résolue.

### OwnerPSK expérimental (0.4.23)

Le bouton **OwnerPSK** de la barre de découverte ouvre trois fonctions :

1. **Diagnostiquer cette adresse** : détecte le port, lit l’état OCF sans
   certificat client avec vérification du serveur et sonde le premier échange
   ECDHE-PSK. Aucun cookie ni identité PSK n’est envoyé par cette sonde. Une
   réponse ne prouve ni l’autorisation ni la compatibilité d’une association.
2. **Importer depuis une sauvegarde iPhone** : charge le fichier SmartThings
   `Library/Security/oic_svr_db_client.dat`, décode son CBOR imbriqué et liste
   les enregistrements OwnerPSK (`credtype=1`). L’utilisateur sélectionne les
   appareils, renseigne leur adresse IPv4, puis le plugin vérifie les identités
   et les lectures métier avant de lancer leur découverte ciblée. Le fichier
   n’est pas conservé et les clés ne sont pas journalisées. Voir le
   [guide iPhone OwnerPSK](docs/OWNERPSK_IPHONE.md).
3. **Utiliser une clé déjà provisionnée** : renseigner les UUID OCF du propriétaire
   et de l’appareil, puis la clé de 16 ou 32 octets (32 ou 64 caractères
   hexadécimaux). Le plugin vérifie une nouvelle session PSK, l’identité de
   l’appareil, le propriétaire et une lecture métier avant de remplacer le
   fichier local. Un échec conserve la clé précédente. Utiliser ensuite
   **Ajouter par IP** pour créer l’équipement.

Le transport utilise `ECDHE-PSK-AES128-CBC-SHA256` et l’UUID propriétaire sous
forme de 16 octets. Le moteur DTLS OwnerPSK conserve explicitement la longueur
de cette identité et accepte donc les UUID binaires contenant des octets nuls.
Python 3 et le paquet système `python3-cryptography` sont nécessaires.
Les secrets circulent vers le transport par un tube privé, jamais par les arguments
ou l’environnement. Le fichier de clé est privé (0600, répertoire 0700) et protégé
contre l’exécution HTTP. Les sauvegardes du répertoire `data` contiennent ces secrets.
La clé est associée à l’IP et à l’UUID du module. Lors du suivi DHCP, le plugin
vérifie automatiquement cette association sur la nouvelle adresse. Il ne remplace
jamais la clé d’un autre appareil. Si l’association ne peut pas être confirmée,
vérifiez l’adresse et la configuration OwnerPSK. Le transport confirme l’UUID avant
chaque session de lecture ou de pilotage. L’authentification PSK prouve la possession
du secret partagé ; elle ne repose pas sur un certificat serveur.

**Limite actuelle pour le MIM-H04EN :** il est déjà associé (`owned:true`). Le
parcours Samsung accordant une nouvelle association pour ce modèle n’est pas
publiquement disponible ni validé. Le plugin ne fournit donc pas de bouton de
prise de propriété, ne réinitialise pas l’appareil et n’écrit pas `/oic/sec/*`.
Il ne sait pas extraire ou créer une clé utilisable à partir des seules ressources
publiques. L’import exige une clé déjà installée par un parcours autorisé.

Le calcul pur OwnerPSK est implémenté et testé pour les méthodes constructeur
`2` et `65282` et la session `ECDHE-ECDSA-AES128-GCM-SHA256`. Il n’est pas appelé
sur une session publique : obtenir une session constructeur autorisée et finaliser
une transaction OTM reste une étape distincte, non implémentée pour le MIM-H04EN.
La recherche repose sur [la note OCF-PKI de SmartThings-Local](https://github.com/QuiteYellow/SmartThings-Local/blob/main/docs/ocf-pki-laundry.md),
validée sur des appareils de lavage, pas sur cette PAC. Aucun succès de transport
local simulé ne constitue une validation sur le boîtier réel.

## Widgets

Chaque équipement peut utiliser soit le widget standard du core Jeedom, soit
le widget LocalThings depuis l'onglet **Équipement**. Le widget LocalThings
conserve le bandeau et l'apparence du core Jeedom. Sa page principale affiche
au maximum trois états utiles, les réglages actionnables et les commandes
principales de l'appareil.

Sur les appareils de lavage, les sélecteurs annoncés par la machine (cycle,
température, essorage, rinçages et options comme Bubble Soak ou Add Wash) sont
présentés ensemble avant les commandes de démarrage, pause et arrêt. Les autres
familles disposent de la même organisation adaptée à leurs réglages.

La commande **Options disponibles** correspond au catalogue technique
`supportedOptions` fourni par le firmware. Le mappeur l'utilise comme source
de secours pour construire le sélecteur de programme lorsque `editCourseList`
est absent ou vide. Elle reste disponible dans la configuration avancée pour
le diagnostic, mais son contenu hexadécimal n'est pas affiché dans le widget.

Les informations secondaires sont réparties dans des pages **Entretien**,
**Consommation** et **Informations**. Une page n'est proposée que si l'appareil
remonte des commandes correspondantes. La navigation utilise les onglets déjà
fournis par Jeedom et chaque commande conserve son widget natif.

Les valeurs techniques sont interprétées avant affichage lorsque leur sens est
connu. Pour un lave-linge, l'entretien indique notamment si un nettoyage du
tambour est recommandé, le seuil d'alerte et le nombre de lavages depuis le
dernier nettoyage. La consommation n'affiche que la puissance actuelle, la
consommation totale et, lorsqu'elle existe, celle du cycle. Les réglages de
lavage reprennent les pictogrammes du widget SmartThings pour faciliter leur
lecture. Les informations numériques historisées ouvrent directement
l'historique Jeedom au clic. La page Informations ne conserve que les états
secondaires utiles qui ne sont pas déjà affichés ailleurs.

La capacité Samsung commune `/alarms/vs/0` est également interprétée pour
toutes les familles d'appareils. Les entrées supprimées ou désactivées sont
ignorées ; les alarmes actives apparaissent dans **Entretien** sous une forme
lisible, par exemple « Température élevée — Début : 31/07/2026 23:05 », tout
en conservant le code brut en complément lorsqu'il n'est pas encore connu du
plugin. Les alarmes sont décodées de la même façon lorsque l'appareil les
renvoie directement comme tableau ou comme chaîne JSON.

Les options binaires sont regroupées en interrupteurs On/Off dont l'état suit
la commande d'information associée. La page Santé reprend les contrôles du
transport, des certificats et du rafraîchissement, puis détaille chaque
équipement. Un test de communication DTLS est également disponible après la
dernière erreur dans la configuration de l'équipement. Les unités explicites
des appareils sont normalisées pour Jeedom ; les mesures courantes reçoivent
une unité cohérente même lorsque le firmware ne l'annonce pas.
Les états **Lessive restante**, **Alerte de lessive** et leurs équivalents
pour l'adoucissant sont affichés séparément lorsqu'ils existent. Ils restent
en lecture seule si l'appareil ne publie aucune ressource modifiable : le
plugin ne déduit jamais une action d'écriture à partir d'un simple état.
Les informations numériques exprimées en pourcentage disposent également
d'une barre de progression qui suit les mises à jour natives Jeedom.

Le rafraîchissement automatique utilise deux cadences indépendantes. Chaque
équipement emploie l'intervalle **en ligne** tant que sa dernière communication
est réussie, puis l'intervalle **hors ligne** après un échec. Dès que
l'appareil répond à nouveau, la cadence en ligne est rétablie automatiquement.
Les deux intervalles peuvent descendre à 10 secondes grâce à une tâche cron
Jeedom en mode démon. Pour une nouvelle installation, les valeurs par défaut
sont de 1 minute en ligne et de 5 minutes hors ligne.

## Compatibilité

Les appareils doivent exposer un service CoAP-DTLS sur un port IPv4 annoncé
par OCF, ou sur le port UDP `5684` ou
dans la plage `49152-49160`, et accepter l’authentification utilisée par le
plugin. La présence d’un port ouvert ne garantit pas à elle seule la compatibilité.
Les générations plus anciennes qui n'exposent que le port
HTTPS `8888` ne sont pas prises en charge.

Familles reconnues par le mappeur embarqué : climatiseurs, analyseurs et
purificateurs d'air, déshumidificateurs, pompes à chaleur Samsung EHS,
sèche-linge, fours, micro-ondes, plaques de cuisson gaz ou induction, hottes,
cuisinières, lave-vaisselle, réfrigérateurs, lave-linge, purificateurs d'eau,
stations d'aspirateur et armoires AirDresser. Le typage et le mapping sont
contrôlés localement avec les fixtures publiques du projet `mbillow/localthings`.

Certaines écritures exigent que **Smart Control** soit activé sur l'appareil.
Le contournement proposé dans la configuration d'un équipement ne doit être
utilisé que pour les modèles qui acceptent explicitement ces commandes.

## Sécurité

Le plugin utilise un port UDP temporaire pour chaque session avec un appareil
et, pour le port `5684`, un relais limité à la boucle locale pour OpenSSL. Seules les réponses de
l'adresse interrogée sont relayées ; un changement de port initial exige une
réponse DTLS `HelloVerifyRequest` valide, puis le pair est fixé pour la session.
OpenSSL continue de vérifier le certificat distant.
Les clés privées sont stockées dans
`data/` avec des permissions restrictives et ne sont jamais retournées par
les diagnostics.

Le mécanisme d'authentification local repose sur les certificats décrits par
le projet LocalThings. L'installation simplifiée télécharge le bundle public
AC14K_M utilisé par l'outil amont ; l'installation manuelle permet de garder
la maîtrise de sa provenance. La feuille client RSA est générée localement et
signée en SHA-256, conformément au flux de configuration de LocalThings. La
chaîne AC14K_M comporte elle-même des éléments historiques acceptés uniquement
sur ce canal DTLS local.

Le bundle communautaire est téléchargé depuis une révision Git déterminée et
son empreinte SHA-256 est contrôlée avant installation. La lecture du
certificat public de la passerelle Samsung tente d'abord une validation TLS
complète. Si la chaîne système ne permet pas cette validation, le plugin
effectue une seconde tentative TLS sans validation et inscrit clairement ce
repli dans le journal afin de préserver la compatibilité.

N'utilisez le plugin que pour des appareils et un réseau dont vous êtes
propriétaire ou administrateur.

## Limites connues

- Un appareil Samsung n'accepte généralement qu'un seul client DTLS actif.
  Home Assistant LocalThings, les scripts de test et ce plugin ne doivent pas
  piloter simultanément le même appareil.
- Les appareils absents, éteints ou non compatibles peuvent ralentir une
  découverte réseau ; son exécution reste asynchrone.
- Le fonctionnement quotidien est local, mais la première installation
  simplifiée des certificats accède à GitHub et au certificat public de la
  passerelle Samsung.
- Les ressources inconnues sont conservées en informations de diagnostic,
  sans commande d'écriture hasardeuse.

## Licences

Le plugin est distribué sous GPL-3.0-or-later. Le comportement protocolaire
est adapté des travaux de [mbillow/localthings](https://github.com/mbillow/localthings)
et [QuiteYellow/SmartThings-Local](https://github.com/QuiteYellow/SmartThings-Local), sous
licence MIT ; les textes correspondants sont conservés dans
`docs/attributions/`.

### Climatisations, kit Wi-Fi MIM-H04EN et PAC EHS : état de validation

L’installation signalée comprend une PAC EHS Mono HT Quiet de 8 kW et trois
climatisations. Le MIM-H04EN interrogé est le boîtier Wi-Fi de cette PAC,
avec le firmware `20260320.1` : les refus d'accès du 26 et du 28 septembre
concernent donc bien son interface locale. L'attribution précédente à une
climatisation était erronée.

Le modèle `SAC_EHS_MONO` identifie un profil EHS même lorsque Samsung annonce
`oic.d.airconditioner`. Une ressource `controllerstatus.ehs` dans un répertoire
ne suffit pas à classer le kit Wi-Fi lui-même comme PAC.
Les informations « Accesspoint », « Items » et « Selfhealing » ne constituent
pas des états de chauffage. Les équipements déjà créés sont conservés ;
un échec d’accès reste signalé.

Un retour CoAP **4.01** indique un accès non autorisé à la ressource demandée.
Il reste à établir une autorisation permettant la lecture des états, puis le
pilotage. Pour poursuivre le diagnostic depuis le plugin, activer **Debug**,
lancer **Ajouter par IP** et transmettre le journal de cette découverte.
Les types de ressources et les refus sont journalisés, sans leurs valeurs privées.

### Diagnostic OCF et méthode OwnerPSK (0.4.19)

La découverte lit les ressources accessibles pendant au maximum quatre minutes
par endpoint en mode sans certificat (128 ressources au plus). Les lectures sont
espacées et peuvent être retransmises ; le bouton d’arrêt reste actif. Les refus
CoAP, les délais et les ressources non testées sont comptés séparément. Une
réponse refusée ne provoque plus une nouvelle tentative avec le même certificat.
Le rafraîchissement des équipements déjà enregistrés conserve son budget de
25 secondes. Une collecte partielle ne signifie pas que toutes les ressources
restantes sont interdites.

La connexion DTLS et la consultation de `/oic/res` ne suffisent pas à créer un
équipement fonctionnel : au moins un état de fonctionnement reconnu doit être
reçu. Les autres informations non sensibles obtenues sont alors également
mappées dans Jeedom, en lecture seule.

La [méthode OCF-PKI documentée par SmartThings-Local](https://github.com/QuiteYellow/SmartThings-Local/blob/main/docs/ocf-pki-laundry.md)
valide un accès complet sur deux WD53 après une autorisation liée au compte,
un passage temporaire dans une fenêtre constructeur, puis l’installation et
la vérification d’une clé OwnerPSK propre à chaque appareil. Le parcours
d’autorisation signé n’est pas fourni comme procédure publique portable.
La dérivation cryptographique seule ne donne aucun droit sur un appareil
qui reste associé à son propriétaire actuel.

Sur le kit Wi-Fi interrogé, `owned:true`, `isop:true`, une connexion sans certificat réussie
et des réponses CoAP 4.01 ne prouvent donc pas que ce parcours est applicable.
`additionalauthrequired:false` ne vaut pas autorisation de lecture des états.
Le plugin ne réinitialise pas l’appareil et ne modifie ni ses propriétaires,
ni ses clés, ni ses ACL. Il n’implémente pas encore l’association OwnerPSK.
Le modèle exact et un parcours d’autorisation constructeur validé pour celui-ci
sont nécessaires pour aller au-delà des ressources déjà accessibles.

---

<p align="center">
  <a href="https://github.com/sponsors/Flobul">
    <img src="https://img.shields.io/badge/Sponsoriser%20ce%20projet-%E2%9D%A4-EA4AAA?style=for-the-badge&logo=githubsponsors" alt="Sponsoriser ce projet sur GitHub">
  </a>
</p>
