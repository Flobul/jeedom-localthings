<?php
if (!isConnect('admin')) {
    throw new Exception(__('401 - Accès non autorisé', __FILE__));
}
$plugin = plugin::byId('localthings');
sendVarToJS('eqType', $plugin->getId());
$eqLogics = eqLogic::byType($plugin->getId());
?>
<link rel="stylesheet" href="core/php/getResource.php?file=/plugins/localthings/desktop/css/localthings.css">

<div class="row row-overflow" id="div_localthings">
    <div class="col-xs-12 eqLogicThumbnailDisplay">
        <legend><i class="fas fa-cog"></i> {{Gestion}}</legend>
        <div class="eqLogicThumbnailContainer localthings-management">
            <div class="localthings-management-group localthings-management-actions">
            <div class="cursor eqLogicAction logoSecondary" data-action="gotoPluginConf">
                <i class="fas fa-wrench"></i><br>
                <span>{{Configuration}}</span>
            </div>
            <div class="cursor logoSecondary" id="bt_healthLocalthings">
                <i class="fas fa-heartbeat"></i><br>
                <span>{{Santé}}</span>
            </div>
            <div class="cursor logoPrimary" id="bt_scanLocalthings">
                <i class="fas fa-satellite-dish"></i><br>
                <span>{{Découvrir}}</span>
            </div>
        </div>
            <?php if (version_compare((string) jeedom::version(), '4.4.0', '>=')) { ?>
            <div class="localthings-management-group localthings-management-community">
                <div class="cursor eqLogicAction logoSecondary" data-action="createCommunityPost" data-plugin_id="localthings" role="button" tabindex="0" aria-label="{{Créer un sujet d'assistance sur Community Jeedom}}">
                    <i class="fas fa-comments"></i><br>
                    <span style="color:var(--txt-color)">{{Community}}</span>
                </div>
            </div>
            <?php } ?>
        </div>

        <div class="localthings-discovery-bar">
            <div class="input-group">
                <input id="in_localthings_host" type="text" inputmode="decimal" class="form-control roundedLeft" placeholder="{{Adresse IPv4 de l’appareil}}">
                <span class="input-group-btn">
                    <button type="button" id="bt_ownerPskLocalthings" class="btn btn-default">
                        <i class="fas fa-key"></i> {{OwnerPSK}}
                    </button>
                    <button type="button" id="bt_certificateLocalthings" class="btn btn-warning"
                            data-title="{{Comparer les profils de certificat acceptés par cet appareil}}">
                        <i class="fas fa-certificate"></i> {{Comparer les certificats}}
                    </button>
                    <button type="button" id="bt_probeLocalthings" class="btn btn-primary roundedRight">
                        <i class="fas fa-plus"></i> {{Ajouter par IP}}
                    </button>
                </span>
            </div>
            <div id="localthings-ownerpsk-panel" class="well" style="display:none; margin-top:10px;">
                <strong>{{OwnerPSK — diagnostic et clé existante}}</strong>
                <p>{{Journal dédié : localthings_ownerpsk. Les autres équipements peuvent rester activés.}}</p>
                <p>{{Le diagnostic lit l’état d’association et sonde le transport PSK sans modifier l’appareil. Une réponse à la sonde ne prouve pas que l’accès est autorisé.}}</p>
                <button type="button" id="bt_ownerPskDiagnose" class="btn btn-info">{{Diagnostiquer cette adresse}}</button>
                <pre id="localthings-ownerpsk-result" style="white-space:pre-wrap;"></pre>
                <div class="localthings-ownerpsk-choice-intro">
                    <strong>{{Choisissez comment fournir la clé OwnerPSK}}</strong>
                    <span>{{Cliquez sur une option ci-dessous pour afficher son formulaire.}}</span>
                </div>
                <details id="localthings-ownerpsk-database-panel" class="localthings-ownerpsk-method" open>
                    <summary>
                        <span class="localthings-ownerpsk-method-icon"><i class="fas fa-mobile-alt"></i></span>
                        <span class="localthings-ownerpsk-method-copy">
                            <strong>{{Importer depuis une sauvegarde iPhone}}</strong>
                            <small class="localthings-ownerpsk-method-description">{{Sélectionner le fichier oic_svr_db_client.dat et choisir les appareils à ajouter.}}</small>
                        </span>
                        <span class="localthings-ownerpsk-method-action">
                            <span class="localthings-ownerpsk-open-label">{{Ouvrir}}</span>
                            <span class="localthings-ownerpsk-close-label">{{Refermer}}</span>
                            <i class="fas fa-chevron-down"></i>
                        </span>
                    </summary>
                    <div class="localthings-ownerpsk-method-body">
                        <p>{{Sélectionnez le fichier SmartThings Library/Security/oic_svr_db_client.dat déjà extrait de la sauvegarde. Il est décodé en mémoire, n’est pas conservé et son contenu n’est jamais écrit dans les logs.}}</p>
                        <div class="help-block localthings-ownerpsk-guidance">
                            <strong>{{Pour obtenir une clé utilisable}}</strong>
                            <ul style="margin-bottom:0;">
                                <li>{{Utilisez la sauvegarde du téléphone qui a appairé l’appareil (pas un autre téléphone) et une sauvegarde chiffrée : le dossier Security n’est présent que dans ce cas.}}</li>
                                <li>{{Fichier à extraire : Library/Security/oic_svr_db_client.dat (fileID f838d92e… dans la sauvegarde). Un outil comme iphone_backup_decrypt extrait les sauvegardes chiffrées.}}</li>
                                <li>{{Si aucune clé n’est utilisable (entrées credtype 8 = trust_ca), ré-appairez l’appareil via Easy Connect / code PIN (oxm 1) dans SmartThings, puis refaites une sauvegarde chiffrée.}}</li>
                            </ul>
                        </div>
                        <div class="input-group">
                            <input id="in_ownerPskDatabase" class="form-control" type="file" accept=".dat,application/octet-stream">
                            <span class="input-group-btn">
                                <button type="button" id="bt_ownerPskDatabase" class="btn btn-default roundedRight">
                                    <i class="fas fa-search"></i> {{Analyser}}
                                </button>
                            </span>
                        </div>
                        <div id="localthings-ownerpsk-database-summary" class="help-block"></div>
                        <div id="localthings-ownerpsk-credentials" class="table-responsive" style="display:none; margin-top:10px;">
                            <table class="table table-condensed table-bordered">
                                <thead>
                                    <tr>
                                        <th style="width:36px;"><input id="cb_ownerPskSelectAll" type="checkbox" aria-label="{{Tout sélectionner}}"></th>
                                        <th>{{Appareil OCF}}</th>
                                        <th>{{UUID propriétaire}}</th>
                                        <th>{{OwnerPSK}}</th>
                                        <th>{{Adresse IPv4}}</th>
                                        <th>{{État}}</th>
                                    </tr>
                                </thead>
                                <tbody id="tb_ownerPskCredentials"></tbody>
                            </table>
                            <button type="button" id="bt_ownerPskImportSelected" class="btn btn-primary">
                                <i class="fas fa-file-import"></i> {{Vérifier et ajouter la sélection}}
                            </button>
                        </div>
                    </div>
                </details>
                <details class="localthings-ownerpsk-method">
                    <summary>
                        <span class="localthings-ownerpsk-method-icon"><i class="fas fa-keyboard"></i></span>
                        <span class="localthings-ownerpsk-method-copy">
                            <strong>{{Utiliser une clé OwnerPSK déjà provisionnée}}</strong>
                            <small class="localthings-ownerpsk-method-description">{{Saisir manuellement les UUID OCF et la clé hexadécimale.}}</small>
                        </span>
                        <span class="localthings-ownerpsk-method-action">
                            <span class="localthings-ownerpsk-open-label">{{Ouvrir}}</span>
                            <span class="localthings-ownerpsk-close-label">{{Refermer}}</span>
                            <i class="fas fa-chevron-down"></i>
                        </span>
                    </summary>
                    <div class="localthings-ownerpsk-method-body">
                        <p>{{Cette clé doit déjà être installée dans l’appareil par une association autorisée. Le plugin ne peut pas la récupérer depuis les informations publiques. Elle sera enregistrée seulement après vérification de l’appareil, du propriétaire et des lectures métier.}}</p>
                        <label for="in_ownerPskOwner">{{UUID OCF du propriétaire}}</label>
                        <input id="in_ownerPskOwner" class="form-control" type="text" autocomplete="off" spellcheck="false">
                        <label for="in_ownerPskDevice">{{UUID OCF de l’appareil}}</label>
                        <input id="in_ownerPskDevice" class="form-control" type="text" autocomplete="off" spellcheck="false">
                        <label for="in_ownerPskKey">{{OwnerPSK (32 ou 64 caractères hexadécimaux)}}</label>
                        <input id="in_ownerPskKey" class="form-control" type="password" autocomplete="new-password" spellcheck="false">
                        <button type="button" id="bt_ownerPskImport" class="btn btn-primary">{{Vérifier et enregistrer la clé}}</button>
                    </div>
                </details>
            </div>
            <div id="localthings-certificate-result" class="localthings-certificate-result" style="display:none;"></div>
            <div id="localthings-scan-progress" class="progress" style="display:none;">
                <div class="progress-bar progress-bar-striped active" role="progressbar" style="width:0%"></div>
            </div>
        </div>

        <legend><i class="fas fa-mobile-alt"></i> {{Mes appareils}}</legend>
        <div class="input-group" style="margin:5px;">
            <input class="form-control roundedLeft" placeholder="{{Rechercher}}" id="in_searchEqlogic">
            <span class="input-group-btn">
                <button type="button" id="bt_resetSearch" class="btn btn-default roundedRight" data-title="{{Réinitialiser}}">
                    <i class="fas fa-times"></i>
                </button>
            </span>
        </div>
        <div class="eqLogicThumbnailContainer" id="localthings-device-list">
            <?php foreach ($eqLogics as $eqLogic) {
                $opacity = $eqLogic->getIsEnable() ? '' : 'disableCard';
                $connectedCmd = $eqLogic->getCmd('info', 'connected');
                $connected = is_object($connectedCmd) && (int) $connectedCmd->execCmd() === 1;
                $deviceType = trim((string) $eqLogic->getConfiguration('device_type', 'unknown'));
                $host = trim((string) $eqLogic->getConfiguration('host', ''));
                $port = (int) $eqLogic->getConfiguration('port', 0);
                $endpoint = $host !== '' ? $host . ($port > 0 ? ':' . $port : '') : __('IP inconnue', __FILE__);
                $cardTitle = ($connected ? __('Connecté', __FILE__) : __('Déconnecté', __FILE__))
                    . ' <br> ' . __('Type', __FILE__) . ' : ' . ($deviceType !== '' ? $deviceType : __('inconnu', __FILE__))
                    . ' <br> ' . __('IP', __FILE__) . ' : ' . $endpoint;
            ?>
                <div class="eqLogicDisplayCard cursor <?php echo $opacity; ?>"
                     data-eqLogic_id="<?php echo $eqLogic->getId(); ?>"
                     data-title="<?php echo htmlspecialchars($cardTitle, ENT_QUOTES, 'UTF-8'); ?>"
                     tooltip="<?php echo htmlspecialchars($cardTitle, ENT_QUOTES, 'UTF-8'); ?>">
                    <img src="<?php echo $eqLogic->getImage(); ?>" alt="">
                    <br>
                    <span class="name"><?php echo $eqLogic->getHumanName(true, true); ?></span>
                </div>
            <?php } ?>
        </div>
        <?php if (count($eqLogics) === 0) { ?>
            <div class="alert alert-info text-center" id="localthings-empty-state">
                {{Aucun appareil local découvert. Configurez les certificats puis lancez une découverte.}}
            </div>
        <?php } ?>
    </div>

    <div class="col-xs-12 eqLogic" style="display:none;">
        <div class="input-group pull-right" style="display:inline-flex;">
            <span class="input-group-btn">
                <button type="button" class="btn btn-sm btn-default eqLogicAction roundedLeft" data-action="configure">
                    <i class="fas fa-cogs"></i><span class="hidden-xs"> {{Configuration avancée}}</span>
                </button>
                <button type="button" class="btn btn-sm btn-warning" id="bt_refreshLocalthings">
                    <i class="fas fa-sync"></i> {{Actualiser}}
                </button>
                <button type="button" class="btn btn-sm btn-success eqLogicAction" data-action="save">
                    <i class="fas fa-check-circle"></i> {{Sauvegarder}}
                </button>
                <button type="button" class="btn btn-sm btn-danger eqLogicAction roundedRight" data-action="remove">
                    <i class="fas fa-minus-circle"></i> {{Supprimer}}
                </button>
            </span>
        </div>
        <ul class="nav nav-tabs" role="tablist">
            <li role="presentation">
                <a href="#" class="eqLogicAction" data-action="returnToThumbnailDisplay"><i class="fas fa-arrow-circle-left"></i></a>
            </li>
            <li role="presentation" class="active">
                <a href="#eqlogictab" role="tab" data-toggle="tab"><i class="fas fa-tachometer-alt"></i> {{Équipement}}</a>
            </li>
            <li role="presentation">
                <a href="#commandtab" role="tab" data-toggle="tab"><i class="fas fa-list"></i> {{Commandes}}</a>
            </li>
        </ul>

        <div class="tab-content">
            <div role="tabpanel" class="tab-pane active" id="eqlogictab">
                <form class="form-horizontal">
                    <fieldset>
                        <div class="col-lg-6">
                            <legend><i class="fas fa-wrench"></i> {{Paramètres généraux}}</legend>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">{{Nom}}</label>
                                <div class="col-sm-7">
                                    <input type="hidden" class="eqLogicAttr" data-l1key="id">
                                    <input type="text" class="eqLogicAttr form-control" data-l1key="name">
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">{{Objet parent}}</label>
                                <div class="col-sm-7">
                                    <select class="eqLogicAttr form-control" data-l1key="object_id">
                                        <option value="">{{Aucun}}</option>
                                        <?php foreach (jeeObject::buildTree(null, false) as $object) {
                                            echo '<option value="' . $object->getId() . '">'
                                                . str_repeat('&nbsp;&nbsp;', $object->getConfiguration('parentNumber'))
                                                . htmlspecialchars($object->getName(), ENT_QUOTES, 'UTF-8')
                                                . '</option>';
                                        } ?>
                                    </select>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">{{Catégorie}}</label>
                                <div class="col-sm-8">
                                    <?php foreach (jeedom::getConfiguration('eqLogic:category') as $key => $value) {
                                        echo '<label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="category" data-l2key="'
                                            . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . '">'
                                            . htmlspecialchars($value['name'], ENT_QUOTES, 'UTF-8') . '</label>';
                                    } ?>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">{{Options}}</label>
                                <div class="col-sm-7">
                                    <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isEnable">{{Activer}}</label>
                                    <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isVisible">{{Visible}}</label>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">
                                    {{Contrôle sans Smart Control}}
                                    <sup><i class="fas fa-question-circle" data-title="{{Contourne le verrou de sécurité local pour les appareils qui acceptent certaines commandes même lorsque Smart Control est désactivé. À utiliser uniquement si nécessaire.}}"></i></sup>
                                </label>
                                <div class="col-sm-7">
                                    <label class="checkbox-inline">
                                        <input type="checkbox" class="eqLogicAttr" data-l1key="configuration" data-l2key="bypass_remote_control">
                                        {{Autoriser}}
                                    </label>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">
                                    {{Widget}}
                                    <sup><i class="fas fa-question-circle" data-title="{{Le widget LocalThings organise les commandes natives Jeedom selon le type de l’appareil.}}"></i></sup>
                                </label>
                                <div class="col-sm-7">
                                    <select class="eqLogicAttr form-control" data-l1key="display" data-l2key="widgetTmpl">
                                        <option value="0">{{Widget du core Jeedom}}</option>
                                        <option value="1">{{Widget LocalThings}}</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-6">
                            <legend><i class="fas fa-info-circle"></i> {{Informations locales}}</legend>
                            <?php
                            $fields = array(
                                'device_id' => __('Identifiant', __FILE__),
                                'host' => __('Adresse IP', __FILE__),
                                'port' => __('Port DTLS', __FILE__),
                                'connection_type' => __('Type de connexion', __FILE__),
                                'access_mode' => __('Accès à l’appareil', __FILE__),
                                'manufacturer' => __('Fabricant', __FILE__),
                                'model' => __('Modèle', __FILE__),
                                'device_type' => __('Type', __FILE__),
                                'last_communication' => __('Dernière communication', __FILE__),
                                'last_error' => __('Dernière erreur', __FILE__),
                            );
                            foreach ($fields as $key => $label) { ?>
                                <div class="form-group">
                                    <label class="col-sm-4 control-label"><?php echo $label; ?></label>
                                    <div class="col-sm-8">
                                        <?php if ($key === 'connection_type') { ?>
                                            <span class="eqLogicAttr label label-info localthings-connection-badge" data-l1key="configuration" data-l2key="connection_type"></span>
                                        <?php } else { ?>
                                            <span class="eqLogicAttr localthings-value" data-l1key="configuration" data-l2key="<?php echo $key; ?>"></span>
                                        <?php } ?>
                                    </div>
                                </div>
                            <?php } ?>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">{{Communication}}</label>
                                <div class="col-sm-8">
                                    <button type="button" class="btn btn-default" id="bt_testCommunicationLocalthings">
                                        <i class="fas fa-satellite-dish"></i> {{Tester la communication}}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </fieldset>
                </form>
            </div>
            <div role="tabpanel" class="tab-pane" id="commandtab">
                <div class="alert alert-info">
                    {{Les commandes sont générées depuis les capacités réellement annoncées par l’appareil. Les commandes personnalisées ne sont pas supprimées lors d’une resynchronisation.}}
                </div>
                <div class="table-responsive">
                    <table id="table_cmd" class="table table-bordered table-condensed">
                        <thead>
                            <tr>
                                <th class="hidden-xs">ID</th>
                                <th>{{Nom}}</th>
                                <th>{{Type}}</th>
                                <th>{{Options}}</th>
                                <th>{{État}}</th>
                                <th>{{Actions}}</th>
                            </tr>
                            <tr class="localthings-command-filters">
                                <th class="hidden-xs"><input type="search" class="form-control input-sm" data-command-filter="id" aria-label="{{Filtrer par ID}}" placeholder="{{ID}}"></th>
                                <th><input type="search" class="form-control input-sm" data-command-filter="name" aria-label="{{Filtrer par nom}}" placeholder="{{Nom}}"></th>
                                <th><input type="search" class="form-control input-sm" data-command-filter="type" aria-label="{{Filtrer par type}}" placeholder="{{Type}}"></th>
                                <th colspan="3"></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php include_file('desktop', 'community', 'js', 'localthings'); ?>

<?php include_file('desktop', 'localthings', 'js', 'localthings'); ?>
<?php include_file('core', 'plugin.template', 'js'); ?>
