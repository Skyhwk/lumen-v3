<?php

namespace App\Services;

use DOMDocument;

class CiscoPhoneCnfXmlService
{
    public static function defaultConfig(): array
    {
        return [
            'device_protocol' => 'SIP',
            'sip_server' => 'sip.intilab.com',
            'sip_port' => '5060',
            'backup_proxy' => '',
            'backup_proxy_port' => '',
            'outbound_proxy' => '',
            'outbound_proxy_port' => '',
            'emergency_proxy' => '',
            'emergency_proxy_port' => '',
            'register_with_proxy' => true,
            'nat_enabled' => false,
            'call_manager_host' => '',
            'messages_number' => '*97',
            'transport_layer_protocol' => 'AUTO',
            'timer_register_expires' => 3600,
            'timer_register_delta' => 5,
            'timer_keep_alive_expires' => 120,
            'timer_subscribe_expires' => 120,
            'timer_subscribe_delta' => 5,
            'timer_t1' => 500,
            'timer_t2' => 4000,
            'timer_invite_expires' => 180,
            'timer_relay_expires' => 180,
            'start_media_port' => 16348,
            'stop_media_port' => 20134,
            'sip_invite_retx' => 6,
            'sip_invite_tx_interval' => 500,
            'sip_invite_tx_max_duration' => 32000,
            'sip_non_invite_retx' => 10,
            'sip_non_invite_tx_interval' => 500,
            'sip_non_invite_tx_max_duration' => 32000,
            'date_template' => 'D/M/Y',
            'time_zone' => 'SE Asia Standard Time',
            'ntp_servers' => [
                ['name' => '0.id.pool.ntp.org', 'ntp_mode' => 'unicast'],
            ],
            'phone_password' => '',
            'background_image_access' => false,
            'phone_personalization_disabled' => true,
            'dnd_call_alert' => 'flashOnly',
            'call_hold_ringback' => '1',
            'call_pickup_enabled' => true,
            'call_pickup_policy' => 'Cisco Call Pickup',
            'call_pickup_url' => '',
            'call_pickup_group_uri' => '',
            'cnf_join_enabled' => true,
            'meet_me_service_url' => '',
            'abbreviated_dial_url' => '',
            'rfc2543_hold' => false,
            'call_hold_ringback_duration' => 10,
            'call_forward_uri' => '',
            'call_transfer_uri' => '',
            'call_transfer_blind_uri' => '',
            'call_transfer_semi_attended_uri' => '',
            'call_transfer_attended_uri' => '',
            'enable_vad' => false,
            'preferred_codec' => 'g711ulaw',
            'g711ulaw_codec_support' => 1,
            'g711alaw_codec_support' => 0,
            'g722_codec_support' => 0,
            'g729_codec_support' => 0,
            'dtmf_avt_payload' => 101,
            'dtmf_db_level' => 3,
            'dtmf_out_of_band' => 'avt',
            // CP-78xx + PBX pihak ketiga (UCM): kpml off agar digit dikumpulkan dulu saat transfer; semi-attended off = tekan Transfer lagi setelah nomor lengkap.
            'kpml' => 0,
            'semi_attended_transfer' => false,
            'transfer_onhook_enabled' => false,
            'network_locale' => 'Indonesia',
            'user_locale' => 'English_United_States',
            'network_load_file' => '',
            'load_information' => '',
            'auto_answer_enabled' => false,
            'auto_answer_mode' => 'auto_answer_with_speakerphone',
            'auto_answer_timer' => 1,
            'voicemail_uri' => '',
            'directory_uri' => '',
            'services_uri' => '',
            'messages_uri' => '',
            'information_uri' => '',
            'proxy_server_port' => 5060,
            'voip_control_port' => 5060,
            'dscp_for_audio' => 184,
            'call_stats' => false,
            'xml_profile' => 'auto',
            'lines' => [
                [
                    'button' => 1,
                    'feature_id' => 9,
                    'name' => '',
                    'display_name' => '',
                    'auth_name' => '',
                    'auth_password' => '',
                    'proxy' => '',
                    'contact' => '',
                    'port' => 5060,
                    'caller_name' => true,
                    'caller_number' => true,
                    'redirected_number' => false,
                    'dialed_number' => true,
                    'max_num_calls' => 4,
                    'busy_trigger' => 2,
                    'ring_setting_idle' => 'Normal',
                    'ring_setting_active' => 'Normal',
                    'shared_line' => false,
                    'message_waiting_lamp_policy' => 1,
                    'message_waiting_amis_policy' => 1,
                    'voice_mail_profile' => '',
                    'auto_answer' => false,
                ],
            ],
        ];
    }

    public static function normalizeMac(string $mac): string
    {
        $clean = strtoupper(preg_replace('/[^A-Fa-f0-9]/', '', $mac));

        if (strlen($clean) !== 12) {
            throw new \InvalidArgumentException('MAC address harus 12 karakter hex (contoh: B4E9B08C1E6B)');
        }

        return $clean;
    }

    public static function buildFilename(string $mac): string
    {
        return 'SEP' . self::normalizeMac($mac) . '.cnf.xml';
    }

    public static function mergeConfig(array $input): array
    {
        $defaults = self::defaultConfig();
        $merged = array_replace_recursive($defaults, $input);

        if (!empty($merged['lines']) && is_array($merged['lines'])) {
            foreach ($merged['lines'] as $index => &$line) {
                $line['button'] = $line['button'] ?? ($index + 1);
                $line['feature_id'] = $line['feature_id'] ?? 9;
                $line['proxy'] = $line['proxy'] ?: ($merged['sip_server'] ?? '');
                $line['port'] = $line['port'] ?? ($merged['sip_port'] ?? 5060);
            }
            unset($line);
        }

        $merged['preferred_codec'] = self::normalizePreferredCodec($merged['preferred_codec'] ?? 'g711ulaw');
        $merged['enable_vad'] = filter_var($merged['enable_vad'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $merged['semi_attended_transfer'] = filter_var($merged['semi_attended_transfer'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $merged['transfer_onhook_enabled'] = filter_var($merged['transfer_onhook_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $merged['kpml'] = (int) ($merged['kpml'] ?? 0);
        $merged['directory_uri'] = '';
        $merged['enable_phonebook'] = filter_var($merged['enable_phonebook'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // CP-3905 sering gagal register jika pakai TCP — defaultkan UDP untuk model basic
        if (self::isBasicPhoneModel($merged['phone_model'] ?? 'CP-3905')) {
            if (strtoupper($merged['transport_layer_protocol'] ?? 'UDP') === 'TCP') {
                $merged['transport_layer_protocol'] = 'UDP';
            }
            $merged['network_locale'] = '';
            $merged['user_locale'] = '';
        }

        return $merged;
    }

    public function generate(
        array $config,
        string $mac,
        string $phoneModel,
        ?string $userId = null,
        ?string $password = null,
        bool $forceEmptyDirectory = false
    ): string {
        $config = self::mergeConfig($config);
        if ($forceEmptyDirectory) {
            $config['directory_uri'] = '';
            $config['enable_phonebook'] = false;
        }
        $config['phone_model'] = trim($phoneModel) ?: 'CP-3905';
        $phoneModel = $config['phone_model'];

        if (self::isCp78xxModel($phoneModel)) {
            return $this->generateCp78xxXml($config, $phoneModel);
        }

        if ($this->shouldUseMinimalProfile($phoneModel, $config)) {
            return $this->generateMinimalXml($config, $phoneModel, $userId, $password);
        }

        return $this->generateFullXml($config, $phoneModel, $userId, $password);
    }

    private function shouldUseMinimalProfile(string $phoneModel, array $config): bool
    {
        $profile = $config['xml_profile'] ?? 'auto';

        if ($profile === 'full') {
            return false;
        }

        if ($profile === 'minimal') {
            return true;
        }

        return self::isBasicPhoneModel($phoneModel);
    }

    /** CP-7811 / 7821 / 7841 / 7861 / 7832 (firmware Enterprise sip78xx). */
    public static function isCp78xxModel(string $model): bool
    {
        $key = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $model));

        return (bool) preg_match('/^CP78\d{2}/', $key);
    }

    /** Enterprise firmware memakai kode angka: 1 TCP, 2 UDP, 3 TLS, 4 TCP+UDP. */
    public static function enterpriseTransportCode(string $transport): string
    {
        $map = ['TCP' => '1', 'UDP' => '2', 'TLS' => '3', 'AUTO' => '4'];

        return $map[strtoupper(trim($transport))] ?? '4';
    }

    /**
     * Struktur mengikuti backup SEP*.cnf.xml CP-7821 yang terbukti register & audio jernih
     * di PBX kantor; hanya nilai per-perangkat yang diganti.
     */
    private function generateCp78xxXml(array $config, string $phoneModel): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;

        $device = $doc->createElement('device');
        $doc->appendChild($device);

        $sipServer = trim((string) ($config['sip_server'] ?? ''));
        $sipPort = (string) ($config['sip_port'] ?? 5060);
        $callManagerHost = trim((string) ($config['call_manager_host'] ?? '')) ?: $sipServer;

        $this->appendTextNode($doc, $device, 'deviceProtocol', 'SIP');

        $devicePool = $doc->createElement('devicePool');
        $dateTimeSetting = $doc->createElement('dateTimeSetting');
        $this->appendTextNode($doc, $dateTimeSetting, 'dateTemplate', $config['date_template'] ?? 'D/M/Y');
        $this->appendTextNode($doc, $dateTimeSetting, 'timeZone', $config['time_zone'] ?? 'SE Asia Standard Time');
        $ntps = $doc->createElement('ntps');
        foreach ($config['ntp_servers'] ?? [] as $ntp) {
            if (empty($ntp['name'])) {
                continue;
            }
            $ntpEl = $doc->createElement('ntp');
            $this->appendTextNode($doc, $ntpEl, 'name', trim($ntp['name']));
            $this->appendTextNode($doc, $ntpEl, 'ntpMode', ucfirst(strtolower($ntp['ntp_mode'] ?? 'unicast')));
            $ntps->appendChild($ntpEl);
        }
        $dateTimeSetting->appendChild($ntps);
        $devicePool->appendChild($dateTimeSetting);

        $callManagerGroup = $doc->createElement('callManagerGroup');
        $members = $doc->createElement('members');
        $member = $doc->createElement('member');
        $member->setAttribute('priority', '0');
        $callManager = $doc->createElement('callManager');
        $ports = $doc->createElement('ports');
        $this->appendTextNode($doc, $ports, 'ethernetPhonePort', '2000');
        $this->appendTextNode($doc, $ports, 'sipPort', $sipPort);
        $this->appendTextNode($doc, $ports, 'securedSipPort', '5061');
        $callManager->appendChild($ports);
        $this->appendTextNode($doc, $callManager, 'processNodeName', $callManagerHost);
        $member->appendChild($callManager);
        $members->appendChild($member);
        $callManagerGroup->appendChild($members);
        $devicePool->appendChild($callManagerGroup);
        $device->appendChild($devicePool);

        $sipProfile = $doc->createElement('sipProfile');

        $sipProxies = $doc->createElement('sipProxies');
        $this->appendTextNode($doc, $sipProxies, 'backupProxy', (string) ($config['backup_proxy'] ?? ''));
        $this->appendTextNode($doc, $sipProxies, 'backupProxyPort', (string) (($config['backup_proxy_port'] ?? '') ?: '5060'));
        $this->appendTextNode($doc, $sipProxies, 'emergencyProxy', (string) ($config['emergency_proxy'] ?? ''));
        $this->appendTextNode($doc, $sipProxies, 'emergencyProxyPort', (string) ($config['emergency_proxy_port'] ?? ''));
        $this->appendTextNode($doc, $sipProxies, 'outboundProxy', (string) ($config['outbound_proxy'] ?? ''));
        $this->appendTextNode($doc, $sipProxies, 'outboundProxyPort', (string) ($config['outbound_proxy_port'] ?? ''));
        $this->appendTextNode($doc, $sipProxies, 'registerWithProxy', ($config['register_with_proxy'] ?? true) ? 'true' : 'false');
        $sipProfile->appendChild($sipProxies);

        // Backup CP-7821 tidak memuat natEnabled; hanya tulis jika memang diaktifkan (telepon di balik NAT).
        if (!empty($config['nat_enabled'])) {
            $this->appendTextNode($doc, $sipProfile, 'natEnabled', 'true');
        }

        $features = $doc->createElement('sipCallFeatures');
        $this->appendTextNode($doc, $features, 'cnfJoinEnabled', ($config['cnf_join_enabled'] ?? true) ? 'true' : 'false');
        $this->appendTextNode($doc, $features, 'callForwardURI', ($config['call_forward_uri'] ?? '') ?: 'x-serviceuri-cfwdall');
        $this->appendTextNode($doc, $features, 'callPickupURI', ($config['call_pickup_url'] ?? '') ?: 'x-cisco-serviceuri-pickup');
        $this->appendTextNode($doc, $features, 'callPickupListURI', 'x-cisco-serviceuri-opickup');
        $this->appendTextNode($doc, $features, 'callPickupGroupURI', ($config['call_pickup_group_uri'] ?? '') ?: 'x-cisco-serviceuri-gpickup');
        $this->appendTextNode($doc, $features, 'meetMeServiceURI', ($config['meet_me_service_url'] ?? '') ?: 'x-cisco-serviceuri-meetme');
        $this->appendTextNode($doc, $features, 'abbreviatedDialURI', 'x-cisco-serviceuri-abbrdial');
        $this->appendTextNode($doc, $features, 'rfc2543Hold', ($config['rfc2543_hold'] ?? false) ? 'true' : 'false');
        $this->appendTextNode($doc, $features, 'callHoldRingback', '2');
        $this->appendTextNode($doc, $features, 'localCfwdEnable', 'true');
        $this->appendTextNode(
            $doc,
            $features,
            'semiAttendedTransfer',
            !empty($config['semi_attended_transfer']) ? 'true' : 'false'
        );
        $this->appendTextNode($doc, $features, 'anonymousCallBlock', '2');
        $this->appendTextNode($doc, $features, 'callerIdBlocking', '2');
        $this->appendTextNode($doc, $features, 'dndControl', '0');
        $this->appendTextNode($doc, $features, 'remoteCcEnable', 'true');
        $sipProfile->appendChild($features);

        $sipStack = $doc->createElement('sipStack');
        $this->appendTextNode($doc, $sipStack, 'sipInviteRetx', '6');
        $this->appendTextNode($doc, $sipStack, 'sipRetx', '10');
        $this->appendTextNode($doc, $sipStack, 'timerInviteExpires', '180');
        $this->appendTextNode($doc, $sipStack, 'timerRegisterExpires', (string) ($config['timer_register_expires'] ?? 3600));
        $this->appendTextNode($doc, $sipStack, 'timerRegisterDelta', '5');
        $this->appendTextNode($doc, $sipStack, 'timerKeepAliveExpires', (string) ($config['timer_keep_alive_expires'] ?? 120));
        $this->appendTextNode($doc, $sipStack, 'timerSubscribeExpires', '120');
        $this->appendTextNode($doc, $sipStack, 'timerSubscribeDelta', '5');
        $this->appendTextNode($doc, $sipStack, 'timerT1', '500');
        $this->appendTextNode($doc, $sipStack, 'timerT2', '4000');
        $this->appendTextNode($doc, $sipStack, 'maxRedirects', '70');
        $this->appendTextNode($doc, $sipStack, 'remotePartyID', 'false');
        $this->appendTextNode($doc, $sipStack, 'userInfo', 'None');
        $sipProfile->appendChild($sipStack);

        $this->appendTextNode($doc, $sipProfile, 'autoAnswerTimer', '1');
        $this->appendTextNode($doc, $sipProfile, 'autoAnswerAltBehavior', 'false');
        $this->appendTextNode($doc, $sipProfile, 'autoAnswerOverride', 'true');
        $this->appendTextNode(
            $doc,
            $sipProfile,
            'transferOnhookEnabled',
            !empty($config['transfer_onhook_enabled']) ? 'true' : 'false'
        );
        // Backup CP-7821 yang jalan tidak berisi preferredCodec / g711*CodecSupport — menghindari perubahan SDP/early media & ringback
        $this->appendTextNode($doc, $sipProfile, 'enableVad', 'false');
        $this->appendTextNode($doc, $sipProfile, 'dtmfAvtPayload', '101');
        $this->appendTextNode($doc, $sipProfile, 'dtmfDbLevel', '3');
        $this->appendTextNode($doc, $sipProfile, 'dtmfOutofBand', 'avt');
        $this->appendTextNode($doc, $sipProfile, 'alwaysUsePrimeLine', 'false');
        $this->appendTextNode($doc, $sipProfile, 'alwaysUsePrimeLineVoiceMail', 'false');
        $this->appendTextNode($doc, $sipProfile, 'kpml', (string) ((int) ($config['kpml'] ?? 0)));
        $this->appendTextNode($doc, $sipProfile, 'phoneLabel', mb_substr(trim((string) ($config['phone_label'] ?? '')) ?: $phoneModel, 0, 15));
        $this->appendTextNode($doc, $sipProfile, 'stutterMsgWaiting', '1');
        $this->appendTextNode($doc, $sipProfile, 'callStats', 'false');
        $this->appendTextNode($doc, $sipProfile, 'silentPeriodBetweenCallWaitingBursts', '10');
        $this->appendTextNode($doc, $sipProfile, 'disableLocalSpeedDialConfig', 'false');

        $sipLines = $doc->createElement('sipLines');
        foreach ($config['lines'] ?? [] as $index => $line) {
            $name = trim((string) ($line['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $displayName = trim((string) ($line['display_name'] ?? '')) ?: $name;
            $ringIdle = (string) ($line['ring_setting_idle'] ?? '4');
            $ringActive = (string) ($line['ring_setting_active'] ?? '5');

            $lineEl = $doc->createElement('line');
            $lineEl->setAttribute('button', (string) ($index + 1));
            $this->appendTextNode($doc, $lineEl, 'featureID', '9');
            $this->appendTextNode($doc, $lineEl, 'featureLabel', $displayName);
            $this->appendTextNode($doc, $lineEl, 'proxy', trim((string) ($line['proxy'] ?? '')) ?: $sipServer);
            $this->appendTextNode($doc, $lineEl, 'port', (string) (($line['port'] ?? '') ?: $sipPort));
            $this->appendTextNode($doc, $lineEl, 'name', $name);
            $this->appendTextNode($doc, $lineEl, 'displayName', $displayName);
            $autoAnswer = $doc->createElement('autoAnswer');
            $this->appendTextNode($doc, $autoAnswer, 'autoAnswerEnabled', !empty($line['auto_answer']) ? '1' : '2');
            $lineEl->appendChild($autoAnswer);
            $this->appendTextNode($doc, $lineEl, 'callWaiting', '3');
            // Diperlukan agar 3-way conference bisa merge (bukan hanya swap); backup 78xx sering tidak memuat tag ini.
            $this->appendTextNode(
                $doc,
                $lineEl,
                'maxNumCalls',
                (string) max(4, (int) ($line['max_num_calls'] ?? 4))
            );
            $this->appendTextNode(
                $doc,
                $lineEl,
                'busyTrigger',
                (string) max(2, (int) ($line['busy_trigger'] ?? 2))
            );
            $this->appendTextNode($doc, $lineEl, 'authName', trim((string) ($line['auth_name'] ?? '')) ?: $name);
            $this->appendTextNode($doc, $lineEl, 'authPassword', (string) ($line['auth_password'] ?? ''));
            $this->appendTextNode($doc, $lineEl, 'sharedLine', !empty($line['shared_line']) ? 'true' : 'false');
            $this->appendTextNode($doc, $lineEl, 'messageWaitingLampPolicy', '1');
            $this->appendTextNode($doc, $lineEl, 'messagesNumber', (string) ($config['messages_number'] ?? '*97'));
            $this->appendTextNode($doc, $lineEl, 'ringSettingIdle', ctype_digit($ringIdle) ? $ringIdle : '4');
            $this->appendTextNode($doc, $lineEl, 'ringSettingActive', ctype_digit($ringActive) ? $ringActive : '5');
            $this->appendTextNode($doc, $lineEl, 'contact', trim((string) ($line['contact'] ?? '')) ?: $name);
            $forward = $doc->createElement('forwardCallInfoDisplay');
            $this->appendTextNode($doc, $forward, 'callerName', 'true');
            $this->appendTextNode($doc, $forward, 'callerNumber', 'false');
            $this->appendTextNode($doc, $forward, 'redirectedNumber', 'false');
            $this->appendTextNode($doc, $forward, 'dialedNumber', 'true');
            $lineEl->appendChild($forward);
            $sipLines->appendChild($lineEl);
        }
        $sipProfile->appendChild($sipLines);

        $this->appendTextNode($doc, $sipProfile, 'voipControlPort', $sipPort);
        $this->appendTextNode($doc, $sipProfile, 'startMediaPort', (string) ($config['start_media_port'] ?? 16348));
        $this->appendTextNode($doc, $sipProfile, 'stopMediaPort', (string) ($config['stop_media_port'] ?? 20134));
        $this->appendTextNode($doc, $sipProfile, 'dscpForAudio', '184');
        $this->appendTextNode($doc, $sipProfile, 'ringSettingBusyStationPolicy', '0');
        $this->appendTextNode($doc, $sipProfile, 'softKeyFile', '');
        $device->appendChild($sipProfile);

        $commonProfile = $doc->createElement('commonProfile');
        $this->appendTextNode($doc, $commonProfile, 'phonePassword', (string) ($config['phone_password'] ?? ''));
        $this->appendTextNode($doc, $commonProfile, 'backgroundImageAccess', 'true');
        $this->appendTextNode($doc, $commonProfile, 'callLogBlfEnabled', '2');
        $device->appendChild($commonProfile);

        $loadInfo = trim((string) ($config['load_information'] ?? ''));
        if ($loadInfo !== '') {
            $this->appendTextNode($doc, $device, 'loadInformation', $loadInfo);
        }

        $vendorConfig = $doc->createElement('vendorConfig');
        foreach ([
            'disableSpeaker' => 'false',
            'disableSpeakerAndHeadset' => 'false',
            'pcPort' => '0',
            'settingsAccess' => '1',
            'garp' => '0',
            'voiceVlanAccess' => '0',
            'videoCapability' => '0',
            'autoSelectLineEnable' => '0',
            'webAccess' => '1',
            'daysDisplayNotActive' => '1,2,3,4,5,6,7',
            'displayOnTime' => '00:00',
            'displayOnDuration' => '00:00',
            'displayIdleTimeout' => '00:10',
            'spanToPCPort' => '1',
            'loggingDisplay' => '1',
            'loadServer' => '',
        ] as $key => $value) {
            $this->appendTextNode($doc, $vendorConfig, $key, $value);
        }
        $device->appendChild($vendorConfig);

        $userLocale = $doc->createElement('userLocale');
        $this->appendTextNode($doc, $userLocale, 'name', '');
        $this->appendTextNode($doc, $userLocale, 'uid', '');
        $this->appendTextNode($doc, $userLocale, 'langCode', 'en_US');
        $this->appendTextNode($doc, $userLocale, 'version', '1.0.0.0-1');
        $this->appendTextNode($doc, $userLocale, 'winCharSet', 'iso-8859-1');
        $device->appendChild($userLocale);

        $this->appendTextNode($doc, $device, 'networkLocale', '');
        $networkLocaleInfo = $doc->createElement('networkLocaleInfo');
        $this->appendTextNode($doc, $networkLocaleInfo, 'name', '');
        $this->appendTextNode($doc, $networkLocaleInfo, 'uid', '');
        $this->appendTextNode($doc, $networkLocaleInfo, 'version', '1.0.0.0-1');
        $device->appendChild($networkLocaleInfo);

        $this->appendTextNode($doc, $device, 'deviceSecurityMode', '1');
        foreach (['authenticationURL', 'directoryURL', 'servicesURL', 'idleURL', 'informationURL', 'messagesURL', 'proxyServerURL'] as $urlNode) {
            $this->appendTextNode($doc, $device, $urlNode, '');
        }
        $this->appendTextNode($doc, $device, 'dscpForSCCPPhoneConfig', '96');
        $this->appendTextNode($doc, $device, 'dscpForSCCPPhoneServices', '0');
        $this->appendTextNode($doc, $device, 'dscpForCm2Dvce', '96');
        $this->appendTextNode($doc, $device, 'transportLayerProtocol', self::enterpriseTransportCode((string) ($config['transport_layer_protocol'] ?? 'AUTO')));
        $this->appendTextNode($doc, $device, 'capfAuthMode', '0');
        $capfList = $doc->createElement('capfList');
        $capf = $doc->createElement('capf');
        $this->appendTextNode($doc, $capf, 'phonePort', '3804');
        $capfList->appendChild($capf);
        $device->appendChild($capfList);

        $phoneServices = $doc->createElement('phoneServices');
        $phoneServices->setAttribute('useHTTPS', 'false');
        $this->appendTextNode($doc, $phoneServices, 'provisioning', '2');
        $phoneServicesList = [
            ['1', 'Missed Calls', 'Application:Cisco/MissedCalls'],
            ['1', 'Received Calls', 'Application:Cisco/ReceivedCalls'],
            ['1', 'Placed Calls', 'Application:Cisco/PlacedCalls'],
            ['2', 'Voicemail', 'Application:Cisco/Voicemail'],
        ];
        $bookUrl = $this->resolveEmbeddedPhonebookUrl($config);
        if ($bookUrl !== '') {
            $title = CiscoPhoneDirectoryXmlService::settingsPayload()['title'] ?: 'Phonebook';
            $phoneServicesList[] = ['1', $title, $bookUrl];
        }
        foreach ($phoneServicesList as [$type, $serviceName, $url]) {
            $service = $doc->createElement('phoneService');
            $service->setAttribute('type', $type);
            $service->setAttribute('category', '0');
            $this->appendTextNode($doc, $service, 'name', $serviceName);
            $this->appendTextNode($doc, $service, 'url', $url);
            $this->appendTextNode($doc, $service, 'vendor', '');
            $this->appendTextNode($doc, $service, 'version', '');
            $phoneServices->appendChild($service);
        }
        $device->appendChild($phoneServices);

        $this->appendTextNode($doc, $device, 'certHash', '');
        $this->appendTextNode($doc, $device, 'encrConfig', 'false');

        return $this->serializeCiscoXml($doc);
    }

    private function resolveEmbeddedPhonebookUrl(array $config): string
    {
        if (empty($config['enable_phonebook'])) {
            return '';
        }

        $service = new CiscoPhoneDirectoryXmlService();
        $url = $service->phonebookServiceUrl();
        if ($url !== '') {
            return $url;
        }

        if (!empty($config['is_preview'])) {
            return CiscoPhoneDirectoryXmlService::defaultDirectoryUrl(true)
                ?: CiscoPhoneDirectoryXmlService::defaultDirectoryUrl(false);
        }

        return '';
    }

    public static function isBasicPhoneModel(string $model): bool
    {
        $model = strtoupper(trim($model));
        $basicPrefixes = ['CP-3905', 'CP-3911', 'CP-3925', 'CP-3941', 'SPA112', 'SPA122', 'SPA303', 'SPA504G', 'SPA508G', 'SPA509G'];

        foreach ($basicPrefixes as $prefix) {
            if (strpos($model, strtoupper($prefix)) === 0) {
                return true;
            }
        }

        return false;
    }

    private function generateMinimalXml(array $config, string $phoneModel, ?string $userId, ?string $password): string
    {
        // CP-3905 & sejenisnya stabil dengan config ringkas (mirip referensi awal yang working)
        $transport = strtoupper($config['transport_layer_protocol'] ?? 'UDP');
        if ($transport !== 'UDP' && $transport !== 'TCP') {
            $transport = 'UDP';
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;

        $device = $doc->createElement('device');
        $doc->appendChild($device);

        $this->appendDevicePool($doc, $device, $config);
        $this->appendMinimalSipProfile($doc, $device, $config, $phoneModel, $transport);
        $this->appendCommonProfile($doc, $device, $config);

        if ($userId !== null && $userId !== '') {
            $this->appendTextNode($doc, $device, 'userId', $userId);
        }

        if ($password !== null && $password !== '') {
            $this->appendTextNode($doc, $device, 'password', $password);
        }

        $this->appendDeviceDirectoryUrl($doc, $device, $config);

        return $this->serializeCiscoXml($doc);
    }

    private function generateFullXml(array $config, string $phoneModel, ?string $userId, ?string $password): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;

        $device = $doc->createElement('device');
        $doc->appendChild($device);

        $this->appendTextNode($doc, $device, 'deviceProtocol', $config['device_protocol'] ?? 'SIP');
        $this->appendDevicePool($doc, $device, $config);
        $this->appendFullSipProfile($doc, $device, $config, $phoneModel);
        $this->appendCommonProfile($doc, $device, $config);
        $this->appendNetworkLocale($doc, $device, $config);
        $this->appendLoadInformation($doc, $device, $config, $phoneModel);
        $this->appendDeviceDirectoryUrl($doc, $device, $config);

        if ($userId !== null && $userId !== '') {
            $this->appendTextNode($doc, $device, 'userId', $userId);
        }

        if ($password !== null && $password !== '') {
            $this->appendTextNode($doc, $device, 'password', $password);
        }

        return $this->serializeCiscoXml($doc);
    }

    private function appendMinimalSipProfile(DOMDocument $doc, \DOMElement $device, array $config, string $phoneModel, string $transport): void
    {
        $sipProfile = $doc->createElement('sipProfile');

        $this->appendTextNode($doc, $sipProfile, 'natEnabled', ($config['nat_enabled'] ?? false) ? 'true' : 'false');
        $this->appendTextNode($doc, $sipProfile, 'userAgent', $phoneModel);
        $this->appendTextNode($doc, $sipProfile, 'transportLayerProtocol', $transport);
        $this->appendTextNode($doc, $sipProfile, 'timerRegisterExpires', (string) ($config['timer_register_expires'] ?? 3600));

        $this->appendSipAudioCodecSettings($doc, $sipProfile, $config, false);
        $this->appendMinimalSipLines($doc, $sipProfile, $config);

        $device->appendChild($sipProfile);
    }

    private function appendFullSipProfile(DOMDocument $doc, \DOMElement $device, array $config, string $phoneModel): void
    {
        $sipProfile = $doc->createElement('sipProfile');

        $this->appendTextNode($doc, $sipProfile, 'natEnabled', ($config['nat_enabled'] ?? false) ? 'true' : 'false');
        $this->appendTextNode($doc, $sipProfile, 'userAgent', $phoneModel);
        $transport = strtoupper($config['transport_layer_protocol'] ?? 'UDP');
        $this->appendTextNode($doc, $sipProfile, 'transportLayerProtocol', in_array($transport, ['UDP', 'TCP', 'TLS'], true) ? $transport : 'UDP');
        $this->appendTextNode($doc, $sipProfile, 'timerRegisterExpires', (string) ($config['timer_register_expires'] ?? 3600));
        $this->appendTextNode($doc, $sipProfile, 'timerRegisterDelta', (string) ($config['timer_register_delta'] ?? 5));
        $this->appendTextNode($doc, $sipProfile, 'timerKeepAliveExpires', (string) ($config['timer_keep_alive_expires'] ?? 120));
        $this->appendTextNode($doc, $sipProfile, 'timerSubscribeExpires', (string) ($config['timer_subscribe_expires'] ?? 120));
        $this->appendTextNode($doc, $sipProfile, 'timerSubscribeDelta', (string) ($config['timer_subscribe_delta'] ?? 5));
        $this->appendTextNode($doc, $sipProfile, 'timerT1', (string) ($config['timer_t1'] ?? 500));
        $this->appendTextNode($doc, $sipProfile, 'timerT2', (string) ($config['timer_t2'] ?? 4000));
        $this->appendTextNode($doc, $sipProfile, 'timerInviteExpires', (string) ($config['timer_invite_expires'] ?? 180));
        $this->appendTextNode($doc, $sipProfile, 'timerRelayExpires', (string) ($config['timer_relay_expires'] ?? 180));
        $this->appendTextNode($doc, $sipProfile, 'startMediaPort', (string) ($config['start_media_port'] ?? 16384));
        $this->appendTextNode($doc, $sipProfile, 'stopMediaPort', (string) ($config['stop_media_port'] ?? 32766));

        if ($this->hasSipProxySettings($config)) {
            $this->appendSipProxies($doc, $sipProfile, $config);
        }

        $this->appendSipCallFeatures($doc, $sipProfile, $config);
        $this->appendSipStack($doc, $sipProfile, $config);
        $this->appendSipAudioCodecSettings($doc, $sipProfile, $config, true);
        $this->appendSipLines($doc, $sipProfile, $config);

        $device->appendChild($sipProfile);
    }

    private function hasSipProxySettings(array $config): bool
    {
        return !empty($config['backup_proxy'])
            || !empty($config['outbound_proxy'])
            || !empty($config['emergency_proxy']);
    }

    private function appendMinimalSipLines(DOMDocument $doc, \DOMElement $sipProfile, array $config): void
    {
        $sipLines = $doc->createElement('sipLines');

        foreach ($config['lines'] ?? [] as $line) {
            if (empty($line['name']) && empty($line['auth_name'])) {
                continue;
            }

            $lineEl = $doc->createElement('line');
            $lineEl->setAttribute('button', (string) ($line['button'] ?? 1));

            $this->appendTextNode($doc, $lineEl, 'featureID', (string) ($line['feature_id'] ?? 9));
            $this->appendTextNode($doc, $lineEl, 'name', $line['name'] ?? '');
            $this->appendTextNode($doc, $lineEl, 'displayName', $line['display_name'] ?? ($line['name'] ?? ''));
            $this->appendTextNode($doc, $lineEl, 'authName', $line['auth_name'] ?? ($line['name'] ?? ''));
            $this->appendTextNode($doc, $lineEl, 'authPassword', $line['auth_password'] ?? '');
            $this->appendTextNode($doc, $lineEl, 'proxy', $line['proxy'] ?? ($config['sip_server'] ?? ''));
            $this->appendTextNode($doc, $lineEl, 'contact', $line['contact'] ?? ($line['name'] ?? ''));

            $forwardCallInfoDisplay = $doc->createElement('forwardCallInfoDisplay');
            $this->appendTextNode($doc, $forwardCallInfoDisplay, 'callerName', ($line['caller_name'] ?? true) ? 'true' : 'false');
            $this->appendTextNode($doc, $forwardCallInfoDisplay, 'callerNumber', ($line['caller_number'] ?? true) ? 'true' : 'false');
            $this->appendTextNode($doc, $forwardCallInfoDisplay, 'redirectedNumber', ($line['redirected_number'] ?? false) ? 'true' : 'false');
            $this->appendTextNode($doc, $forwardCallInfoDisplay, 'dialedNumber', ($line['dialed_number'] ?? true) ? 'true' : 'false');
            $lineEl->appendChild($forwardCallInfoDisplay);

            $sipLines->appendChild($lineEl);
        }

        $sipProfile->appendChild($sipLines);
    }

    private function appendDevicePool(DOMDocument $doc, \DOMElement $device, array $config): void
    {
        $devicePool = $doc->createElement('devicePool');

        $callManagerGroup = $doc->createElement('callManagerGroup');
        $members = $doc->createElement('members');
        $member = $doc->createElement('member');
        $member->setAttribute('priority', '0');

        $callManager = $doc->createElement('callManager');
        $this->appendTextNode($doc, $callManager, 'processNodeName', $config['sip_server'] ?? '');

        $ports = $doc->createElement('ports');
        $this->appendTextNode($doc, $ports, 'sipPort', (string) ($config['sip_port'] ?? 5060));
        $callManager->appendChild($ports);

        $member->appendChild($callManager);
        $members->appendChild($member);
        $callManagerGroup->appendChild($members);
        $devicePool->appendChild($callManagerGroup);

        $dateTime = $doc->createElement('dateTime');
        $dateTimeSetting = $doc->createElement('dateTimeSetting');
        $this->appendTextNode($doc, $dateTimeSetting, 'dateTemplate', $config['date_template'] ?? 'D/M/Y');
        $this->appendTextNode($doc, $dateTimeSetting, 'timeZone', $config['time_zone'] ?? 'SE Asia Standard Time');

        $ntps = $doc->createElement('ntps');
        foreach ($config['ntp_servers'] ?? [] as $ntp) {
            if (empty($ntp['name'])) {
                continue;
            }
            $ntpEl = $doc->createElement('ntp');
            $this->appendTextNode($doc, $ntpEl, 'name', $ntp['name']);
            $this->appendTextNode($doc, $ntpEl, 'ntpMode', $ntp['ntp_mode'] ?? 'unicast');
            $ntps->appendChild($ntpEl);
        }
        $dateTimeSetting->appendChild($ntps);
        $dateTime->appendChild($dateTimeSetting);
        $devicePool->appendChild($dateTime);

        $device->appendChild($devicePool);
    }

    private function appendSipCallFeatures(DOMDocument $doc, \DOMElement $sipProfile, array $config): void
    {
        $sipCallFeatures = $doc->createElement('sipCallFeatures');
        $this->appendTextNode($doc, $sipCallFeatures, 'cnfJoinEnabled', ($config['cnf_join_enabled'] ?? true) ? 'true' : 'false');
        $this->appendUriNode($doc, $sipCallFeatures, 'callForwardUri', $config['call_forward_uri'] ?? '');
        $this->appendUriNode($doc, $sipCallFeatures, 'callPickupUri', $config['call_pickup_url'] ?? '');
        $this->appendUriNode($doc, $sipCallFeatures, 'callPickupListUri', '#');
        $this->appendUriNode($doc, $sipCallFeatures, 'callPickupGroupUri', $config['call_pickup_group_uri'] ?? '');
        $this->appendUriNode($doc, $sipCallFeatures, 'meetMeServiceUri', $config['meet_me_service_url'] ?? '');
        $this->appendUriNode($doc, $sipCallFeatures, 'abbreviatedDialUri', $config['abbreviated_dial_url'] ?? '');
        $this->appendTextNode($doc, $sipCallFeatures, 'rfc2543Hold', ($config['rfc2543_hold'] ?? false) ? 'true' : 'false');
        $this->appendTextNode($doc, $sipCallFeatures, 'callHoldRingback', $config['call_hold_ringback'] ?? '1');
        $this->appendTextNode($doc, $sipCallFeatures, 'callHoldRingbackDuration', (string) ($config['call_hold_ringback_duration'] ?? 10));
        $this->appendUriNode($doc, $sipCallFeatures, 'callTransferUri', $config['call_transfer_uri'] ?? '');
        $this->appendUriNode($doc, $sipCallFeatures, 'callTransferBlindUri', $config['call_transfer_blind_uri'] ?? '');
        $this->appendUriNode($doc, $sipCallFeatures, 'callTransferSemiAttendedUri', $config['call_transfer_semi_attended_uri'] ?? '');
        $this->appendUriNode($doc, $sipCallFeatures, 'callTransferAttendedUri', $config['call_transfer_attended_uri'] ?? '');
        $this->appendTextNode($doc, $sipCallFeatures, 'dndCallAlert', $config['dnd_call_alert'] ?? 'flashOnly');
        $this->appendTextNode($doc, $sipCallFeatures, 'callPickupEnabled', ($config['call_pickup_enabled'] ?? true) ? 'true' : 'false');
        $this->appendTextNode($doc, $sipCallFeatures, 'callPickupPolicy', $config['call_pickup_policy'] ?? 'Cisco Call Pickup');
        $sipProfile->appendChild($sipCallFeatures);
    }

    private function appendSipStack(DOMDocument $doc, \DOMElement $sipProfile, array $config): void
    {
        $sipStack = $doc->createElement('sipStack');
        $this->appendTextNode($doc, $sipStack, 'sipInviteRetx', (string) ($config['sip_invite_retx'] ?? 6));
        $this->appendTextNode($doc, $sipStack, 'sipInviteTxInterval', (string) ($config['sip_invite_tx_interval'] ?? 500));
        $this->appendTextNode($doc, $sipStack, 'sipInviteTxMaxDuration', (string) ($config['sip_invite_tx_max_duration'] ?? 32000));
        $this->appendTextNode($doc, $sipStack, 'sipNonInviteRetx', (string) ($config['sip_non_invite_retx'] ?? 10));
        $this->appendTextNode($doc, $sipStack, 'sipNonInviteTxInterval', (string) ($config['sip_non_invite_tx_interval'] ?? 500));
        $this->appendTextNode($doc, $sipStack, 'sipNonInviteTxMaxDuration', (string) ($config['sip_non_invite_tx_max_duration'] ?? 32000));
        $sipProfile->appendChild($sipStack);
    }

    private function appendSipProxies(DOMDocument $doc, \DOMElement $sipProfile, array $config): void
    {
        $sipProxies = $doc->createElement('sipProxies');
        if (!empty($config['backup_proxy'])) {
            $this->appendTextNode($doc, $sipProxies, 'backupProxy', $config['backup_proxy']);
            $this->appendTextNode($doc, $sipProxies, 'backupProxyPort', (string) ($config['backup_proxy_port'] ?? ''));
        }
        if (!empty($config['emergency_proxy'])) {
            $this->appendTextNode($doc, $sipProxies, 'emergencyProxy', $config['emergency_proxy']);
            $this->appendTextNode($doc, $sipProxies, 'emergencyProxyPort', (string) ($config['emergency_proxy_port'] ?? ''));
        }
        if (!empty($config['outbound_proxy'])) {
            $this->appendTextNode($doc, $sipProxies, 'outboundProxy', $config['outbound_proxy']);
            $this->appendTextNode($doc, $sipProxies, 'outboundProxyPort', (string) ($config['outbound_proxy_port'] ?? ''));
        }
        $this->appendTextNode($doc, $sipProxies, 'registerWithProxy', ($config['register_with_proxy'] ?? true) ? 'true' : 'false');
        $sipProfile->appendChild($sipProxies);
    }

    private function appendSipAudioCodecSettings(DOMDocument $doc, \DOMElement $sipProfile, array $config, bool $extended): void
    {
        $enableVad = ($config['enable_vad'] ?? false) ? 'true' : 'false';
        $preferredCodec = self::normalizePreferredCodec($config['preferred_codec'] ?? 'g711ulaw');

        $this->appendTextNode($doc, $sipProfile, 'enableVad', $enableVad);
        $this->appendTextNode($doc, $sipProfile, 'preferredCodec', $preferredCodec);
        $this->appendTextNode($doc, $sipProfile, 'dtmfAvtPayload', (string) ($config['dtmf_avt_payload'] ?? 101));
        $this->appendTextNode($doc, $sipProfile, 'dtmfDbLevel', (string) ($config['dtmf_db_level'] ?? 3));
        $this->appendTextNode($doc, $sipProfile, 'dtmfOutofBand', $config['dtmf_out_of_band'] ?? 'avt');
        $this->appendTextNode($doc, $sipProfile, 'g711ulawCodecSupport', (string) ($config['g711ulaw_codec_support'] ?? 1));
        $this->appendTextNode($doc, $sipProfile, 'g711alawCodecSupport', (string) ($config['g711alaw_codec_support'] ?? 0));
        $this->appendTextNode($doc, $sipProfile, 'g722CodecSupport', (string) ($config['g722_codec_support'] ?? 0));
        $this->appendTextNode($doc, $sipProfile, 'g729CodecSupport', (string) ($config['g729_codec_support'] ?? 0));

        if ($extended) {
            $this->appendTextNode($doc, $sipProfile, 'voipControlPort', (string) ($config['voip_control_port'] ?? ($config['sip_port'] ?? 5060)));
            $this->appendTextNode($doc, $sipProfile, 'dscpForAudio', (string) ($config['dscp_for_audio'] ?? 184));
            $this->appendTextNode($doc, $sipProfile, 'callStats', ($config['call_stats'] ?? false) ? 'true' : 'false');
        }
    }

    public static function normalizePreferredCodec(string $codec): string
    {
        $map = [
            'pcmu' => 'g711ulaw',
            'g711ulaw' => 'g711ulaw',
            'g711u' => 'g711ulaw',
            'ulaw' => 'g711ulaw',
            'pcma' => 'g711alaw',
            'g711alaw' => 'g711alaw',
            'g711a' => 'g711alaw',
            'alaw' => 'g711alaw',
            'g729' => 'g729a',
            'g729a' => 'g729a',
        ];

        $key = strtolower(trim($codec));

        return $map[$key] ?? 'g711ulaw';
    }

    private function appendSipLines(DOMDocument $doc, \DOMElement $sipProfile, array $config): void
    {
        $sipLines = $doc->createElement('sipLines');

        foreach ($config['lines'] ?? [] as $line) {
            if (empty($line['name']) && empty($line['auth_name'])) {
                continue;
            }

            $lineEl = $doc->createElement('line');
            $lineEl->setAttribute('button', (string) ($line['button'] ?? 1));

            $this->appendTextNode($doc, $lineEl, 'featureID', (string) ($line['feature_id'] ?? 9));
            $this->appendTextNode($doc, $lineEl, 'name', $line['name'] ?? '');
            $this->appendTextNode($doc, $lineEl, 'displayName', $line['display_name'] ?? ($line['name'] ?? ''));
            $this->appendTextNode($doc, $lineEl, 'authName', $line['auth_name'] ?? ($line['name'] ?? ''));
            $this->appendTextNode($doc, $lineEl, 'authPassword', $line['auth_password'] ?? '');
            $this->appendTextNode($doc, $lineEl, 'proxy', $line['proxy'] ?? ($config['sip_server'] ?? ''));
            $this->appendTextNode($doc, $lineEl, 'port', (string) ($line['port'] ?? ($config['sip_port'] ?? 5060)));
            $this->appendTextNode($doc, $lineEl, 'contact', $line['contact'] ?? ($line['name'] ?? ''));
            $this->appendTextNode($doc, $lineEl, 'maxNumCalls', (string) ($line['max_num_calls'] ?? 2));
            $this->appendTextNode($doc, $lineEl, 'busyTrigger', (string) ($line['busy_trigger'] ?? 1));
            $this->appendTextNode($doc, $lineEl, 'ringSettingIdle', $line['ring_setting_idle'] ?? 'Normal');
            $this->appendTextNode($doc, $lineEl, 'ringSettingActive', $line['ring_setting_active'] ?? 'Normal');
            $this->appendTextNode($doc, $lineEl, 'sharedLine', ($line['shared_line'] ?? false) ? 'true' : 'false');
            $this->appendTextNode($doc, $lineEl, 'messageWaitingLampPolicy', (string) ($line['message_waiting_lamp_policy'] ?? 1));
            $this->appendTextNode($doc, $lineEl, 'messageWaitingAMISPolicy', (string) ($line['message_waiting_amis_policy'] ?? 1));

            if (!empty($line['voice_mail_profile'])) {
                $this->appendTextNode($doc, $lineEl, 'voiceMailProfile', $line['voice_mail_profile']);
            }

            $forwardCallInfoDisplay = $doc->createElement('forwardCallInfoDisplay');
            $this->appendTextNode($doc, $forwardCallInfoDisplay, 'callerName', ($line['caller_name'] ?? true) ? 'true' : 'false');
            $this->appendTextNode($doc, $forwardCallInfoDisplay, 'callerNumber', ($line['caller_number'] ?? true) ? 'true' : 'false');
            $this->appendTextNode($doc, $forwardCallInfoDisplay, 'redirectedNumber', ($line['redirected_number'] ?? false) ? 'true' : 'false');
            $this->appendTextNode($doc, $forwardCallInfoDisplay, 'dialedNumber', ($line['dialed_number'] ?? true) ? 'true' : 'false');
            $lineEl->appendChild($forwardCallInfoDisplay);

            if (!empty($line['auto_answer'])) {
                $autoAnswer = $doc->createElement('autoAnswer');
                $autoAnswer->setAttribute('enabled', 'true');
                $this->appendTextNode($doc, $autoAnswer, 'autoAnswerMode', $config['auto_answer_mode'] ?? 'auto_answer_with_speakerphone');
                $lineEl->appendChild($autoAnswer);
            }

            $sipLines->appendChild($lineEl);
        }

        $sipProfile->appendChild($sipLines);
    }

    private function appendCommonProfile(DOMDocument $doc, \DOMElement $device, array $config): void
    {
        $commonProfile = $doc->createElement('commonProfile');
        $this->appendTextNode($doc, $commonProfile, 'phonePassword', $config['phone_password'] ?? '');

        $backgroundImageAccess = ($config['background_image_access'] ?? false) ? 'true' : 'false';
        $this->appendTextNode($doc, $commonProfile, 'backgroundImageAccess', $backgroundImageAccess);

        $phonePersonalization = $doc->createElement('phonePersonalization');
        $phonePersonalization->setAttribute('disabled', ($config['phone_personalization_disabled'] ?? true) ? '1' : '0');
        $commonProfile->appendChild($phonePersonalization);

        $device->appendChild($commonProfile);
    }

    private function appendNetworkLocale(DOMDocument $doc, \DOMElement $device, array $config): void
    {
        if (empty($config['network_locale']) && empty($config['user_locale'])) {
            return;
        }

        if (!empty($config['network_locale'])) {
            $this->appendTextNode($doc, $device, 'networkLocale', $config['network_locale']);
        }

        if (!empty($config['user_locale'])) {
            $this->appendTextNode($doc, $device, 'userLocale', $config['user_locale']);
        }
    }

    private function appendLoadInformation(DOMDocument $doc, \DOMElement $device, array $config, string $phoneModel): void
    {
        $loadInfo = $config['load_information'] ?? '';
        if ($loadInfo === '' && !empty($config['network_load_file'])) {
            $loadInfo = $config['network_load_file'];
        }

        if ($loadInfo !== '') {
            $loadInformation = $doc->createElement('loadInformation');
            $loadInformation->setAttribute('model', $phoneModel);
            $loadInformation->appendChild($doc->createTextNode($loadInfo));
            $device->appendChild($loadInformation);
        }
    }

    private function appendDeviceDirectoryUrl(DOMDocument $doc, \DOMElement $device, array $config): void
    {
        // Phonebook tidak disematkan ke cnf.xml — CP-78xx bisa stuck "Registration in progress".
    }

    private function appendUriNode(DOMDocument $doc, \DOMElement $parent, string $name, ?string $value): void
    {
        $this->appendTextNode($doc, $parent, $name, ($value !== null && $value !== '') ? $value : '#');
    }

    private function appendTextNode(DOMDocument $doc, \DOMElement $parent, string $name, string $value): void
    {
        $node = $doc->createElement($name);
        $node->appendChild($doc->createTextNode($value));
        $parent->appendChild($node);
    }

    /**
     * Firmware SIP Cisco (78xx/3905) parser XML-nya ketat:
     * - file dari Windows (CRLF + <tag></tag>) register normal
     * - file hasil PHP di Linux (LF + <tag/>) sering stuck "Registering"
     */
    private function serializeCiscoXml(DOMDocument $doc): string
    {
        return $this->normalizeCiscoXmlBytes($doc->saveXML() ?: '');
    }

    public function writeToTftp(string $xml, string $mac): array
    {
        $filename = self::buildFilename($mac);
        $directory = rtrim(env('CISCO_TFTP_PATH', '/srv/tftp'), DIRECTORY_SEPARATOR);
        $fullPath = $directory . DIRECTORY_SEPARATOR . $filename;

        if (!is_dir($directory)) {
            if (!@mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new \RuntimeException("Folder TFTP tidak ditemukan dan gagal dibuat: {$directory}");
            }
        }

        if (!is_writable($directory)) {
            throw new \RuntimeException("Folder TFTP tidak dapat ditulis: {$directory}");
        }

        $xml = $this->normalizeCiscoXmlBytes($xml);
        $written = file_put_contents($fullPath, $xml, LOCK_EX);
        if ($written === false) {
            throw new \RuntimeException("Gagal menulis file konfigurasi: {$fullPath}");
        }

        @chmod($fullPath, 0644);

        return [
            'filename' => $filename,
            'path' => $fullPath,
        ];
    }

    public function removeTftpFile(string $mac): void
    {
        $filename = self::buildFilename($mac);
        $directory = rtrim(env('CISCO_TFTP_PATH', '/srv/tftp'), DIRECTORY_SEPARATOR);
        $fullPath = $directory . DIRECTORY_SEPARATOR . $filename;

        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }

    public function normalizeCiscoXmlBytes(string $xml): string
    {
        if (strncmp($xml, "\xEF\xBB\xBF", 3) === 0) {
            $xml = substr($xml, 3);
        }

        $xml = preg_replace('/<([A-Za-z_][\w.\-]*)([^>]*)\s*\/>/', '<$1$2></$1>', $xml) ?? $xml;
        $xml = str_replace(["\r\n", "\r"], "\n", $xml);
        $xml = str_replace("\n", "\r\n", $xml);

        return $xml;
    }
}
