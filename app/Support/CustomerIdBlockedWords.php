<?php

namespace App\Support;

/**
 * Blocklist untuk id_pelanggan (max 6 karakter).
 * Format kode: 4 huruf + 2 digit atau 3 huruf + 3 digit dengan posisi acak.
 * Kata > 6 di-skip otomatis oleh guard.
 * Bentuk singkat chat (TLOL, GBLK, dll) sengaja dimasukkan.
 * Boleh ditambah manual kapan saja.
 */
class CustomerIdBlockedWords
{
    /**
     * @return string[]
     */
    public static function all(): array
    {
        return array_values(array_unique(array_merge(
            self::english(),
            self::indonesian(),
            self::regional(),
            self::abbreviations(),
            self::legacyFragments(),
            self::additionalWords(),
            self::officialSensitive()
        )));
    }

    /**
     * EN vulgar / adult ≤ 6 char.
     *
     * @return string[]
     */
    private static function english(): array
    {
        return [
            'ANAL', 'ANUS', 'ARSE', 'ASS', 'A55',
            'BITCH', 'BIATCH', 'BYTCH', 'BOOB', 'BOOBS',
            'COCK', 'COCKS', 'CUNT', 'CUNTS',
            'DAMN', 'DICK', 'DICKS',
            'FAG', 'FAGG', 'FAGS', 'FAGOT',
            'FCUK', 'FACK', 'FUK', 'FUKK', 'FUCK', 'FUCKER', 'FKU', 'PHUCK', 'FUCC',
            'GAY', 'GAYY', 'GAI',
            'HOE', 'HOES', 'HORNY',
            'IDIOT', 'IDOT',
            'JIZZ', 'JIZ',
            'MILF', 'DILF',
            'NIGG', 'NIGGER', 'NIGGA', 'NEGRO', 'NIGR',
            'NUDE', 'NUDES',
            'PENIS', 'PISS', 'PORN', 'PORNO',
            'PUSSY',
            'RAPE', 'RAPED', 'RAPIST',
            'SEMEN', 'SEX', 'SEXY', 'SHIT', 'SHITS', 'SHYT', 'SLUT', 'SLUTS', 'SKANK', 'THOT',
            'SUCK', 'SUCKS',
            'TIT', 'TITS', 'TWAT',
            'VAGI', 'VAGINA',
            'WANK', 'WHORE',
            // slur ras / etnis (≤6)
            'COON', 'SPIC', 'KIKE', 'CHINK', 'GOOK', 'DARKY', 'PAKI',
            // obat
            'METH', 'WEED', 'DOPE', 'CRACK',
            // seksual / orientasi kasar
            'PEDO', 'MOLEST', 'TRNY', 'SHEMAL', 'CUM', 'CUMM',
        ];
    }

    /**
     * Indo umum + bentuk pendek yang sering muncul di kode 4–6 char.
     *
     * @return string[]
     */
    private static function indonesian(): array
    {
        return [
            // anjing
            'ANJ', 'ANJG', 'ANJNG', 'AJG', 'AJIG', 'AJINX', 'ANJING', 'ANJIR', 'ANJRIT', 'ANJROT', 'NJING', 'NJIR', 'NJR', 'JNX',
            'ASU', 'ASUU', 'ASUM', 'ASW',
            // hinaan
            'BABI', 'BACOT', 'BCT', 'BAJING', 'BANGSAT', 'BGST', 'BGSD', 'BGSST', 'BANCI', 'BNCI',
            'BENCON', 'BNCNG', 'WARIA', 'WRIA',
            'BEGO', 'BGO', 'BODO', 'BODOH', 'BDH', 'BDHO',
            'BLOON', 'BLON', 'BRGKS', 'BRENGS',
            'BOKEP', 'BKP', 'BUGIL', 'BGL', 'TOBRUT', 'TOBRU',
            'CIBAI', 'CIBAY', 'COK', 'COKIM', 'COLI', 'CUK', 'CUKI', 'CUKIM',
            'DONGOK', 'DNGK', 'DUNGU', 'DNGU',
            'EWE', 'EWEK',
            'GEBLEK', 'GBLK', 'GBL', 'GBLKK', 'GOBLOK', 'GOBL', 'GOBLK',
            'HOMO', 'HAMO', 'LESBI', 'LESB', 'LESBO',
            'ITIL', 'ITL',
            'JABL', 'JABLAY', 'JBLY', 'JANC', 'JNC', 'JNCK', 'JANCOK', 'JANCUK', 'JANCU', 'JCK',
            'JEMB', 'JEMBOT', 'JEMBUT', 'JMBT', 'JMBOT',
            'KIMAK', 'KMK', 'KINTIL', 'KTL', 'KNTL', 'KNTOL', 'KONT', 'KONTOL', 'KUNYUK', 'KNYK',
            'KMPRT', 'KMPANG', 'KEPAR',
            'LONTE', 'LNT', 'LNTE',
            'MAHO', 'MHO', 'MEME', 'MEMEK', 'MMK', 'MEKI', 'MESUM', 'MSM', 'MMPP',
            'MONYET', 'MNYT',
            'NGEHE', 'NGH', 'NGOC', 'NGOCOK', 'NGCK', 'NGNT', 'NGENTO', 'NGENTOT', 'NGNTOT', 'NGTOT', 'NGT',
            'ONANI', 'ONANY', 'OHNANY',
            'PANT', 'PANTAT', 'PNTT', 'PANTEK', 'PNTK', 'PECUN', 'PCN', 'PEJU', 'PJU',
            'PEKOK', 'PKOK', 'PELER', 'PLR', 'PELI', 'PLER', 'PLERR',
            'PEPE', 'PEPEK', 'PPK', 'PUKI', 'PKI', 'PUKIMA', 'PKMK',
            'SARAP', 'SRP', 'SETAN', 'STN', 'SINTING', 'SNTNG', 'SUNDAL', 'SNDL', 'SUNDEL',
            // TAI (3) terlalu mudah false-positive saat leet; pakai bentuk ≥4
            'TAE', 'TAEE', 'TAEK', 'TAHI', 'TAIII', 'TAIK', 'TELEK', 'TLK', 'TAHIH',
            'TEMPEK', 'TMPK', 'TEMPIK', 'TETEK', 'TTK', 'TITIT', 'TOKET', 'TKT',
            'TOLO', 'TOLOL', 'TLOL', 'TLL', 'TOLLL', 'TLOLL',
        ];
    }

    /**
     * Daerah (Jawa / Sunda / Batak / Aceh / dll) yang muat ≤ 6, plus bentuk pendek.
     *
     * @return string[]
     */
    private static function regional(): array
    {
        return [
            // Jawa
            'JANCEK', 'JNCEK', 'NDASMU', 'NDAS', 'RAIMU', 'RAIM', 'SUWAL', 'SWAL',
            'GATEL', 'GTL', 'GATHEL', 'WEDUS', 'WDS',
            // Sunda
            'KANJO', 'KNJO', 'KANJOT', 'KNJT', 'KOPLAK', 'KOPLA', 'KPLK', 'OGOAH', 'OGAH',
            // Batak
            'PUKIM', 'PKIM',
            // Aceh
            'PAPMA', 'PPMA', 'PUKO', 'CAPOK', 'CPK',
            // Betawi / umum
            'KERE',
            // Madura / Minang singkat (sering muncul di chat)
            'JANCOK', 'LANKE', 'LANGE',
        ];
    }

    /**
     * Singkatan kasar (EN + Indo chat slang).
     *
     * @return string[]
     */
    private static function abbreviations(): array
    {
        return [
            // EN
            'STFU', 'GTFO', 'FFS', 'WTF', 'LMFAO', 'LMAO',
            'FCK', 'FCKU', 'FUKU', 'MFER', 'POS', 'SOB',
            'SHT', 'BTCH', 'SLT', 'CNT', 'DCK', 'CCK',
            'OMFG', 'ASF',
            // Indo short / chat (duplikat aman — di-unique di all())
            'GBLK', 'GBL', 'GOBLK', 'TLOL', 'TLL', 'TOLOL',
            'BGST', 'BGSD', 'ANJG', 'AJG', 'JNCK', 'JNC',
            'KNTL', 'MMK', 'NGNT', 'NGTOT', 'BCT', 'BGO', 'BDH',
            'BKP', 'PLR', 'PPK', 'PKOK', 'ASW',
        ];
    }

    /**
     * Fragment dari filter lama + leet-ish yang sering lolos.
     *
     * @return string[]
     */
    private static function legacyFragments(): array
    {
        return [
            'ASEM', 'FUUK', 'LOLI', 'NIGG', 'PIMP', 'SHTS', 'FAGG', 'FACK', 'TITS',
            'RAP1', 'TOL0', 'TOLI', 'TOLU', 'J4NG', 'LOLO',
            'TL0L', 'G8LK', 'G8L', 'G0BL', 'T0L0', 'T0LO',
        ];
        }
    private static function additionalWords(): array
    {
        return [
            /*
                * Indonesia
                */
    
            // Anjing dan variasinya
            'ANJG',
            'ANJK',
            'ANJR',
            'ANJY',
            'AJG',
            'AJNG',
            'NJG',
            'NJNG',
            'NJIR',
            'NJRT',
            'ANJT',
    
            // Asu
            'ASU',
            'ASUU',
            'ASW',
    
            // Bangsat
            'BANG',
            'BANGS',
            'BGS',
            'BGST',
            'BGSD',
            'BGSAT',
            'BANGST',
            'BANGSAT',
    
            // Bajingan / berengsek
            'BAJING',
            'BJNG',
            'BJNGN',
            'BJING',
            'BRNG',
            'BRNGS',
            'BRGSK',
            'BRGKS',
            'BRENG',
            'BRENGS',
    
            // Goblok / geblek
            'GOB',
            'GOBL',
            'GOBLK',
            'GOBLOK',
            'GBLK',
            'GBLOK',
            'GBL',
            'GBLEK',
            'GEBLEK',
    
            // Tolol
            'TOLO',
            'TOLOL',
            'TLOL',
            'TLO',
            'TLL',
            'TOLLL',
            'TLOLL',
    
            // Bego / bodoh / dungu
            'BEGO',
            'BGO',
            'BEGOK',
            'BODO',
            'BODOH',
            'BDH',
            'BDOH',
            'BDHO',
            'DONGO',
            'DONGOK',
            'DNGK',
            'DUNGU',
            'DNGU',
            'DGU',
    
            // Bacot
            'BACOT',
            'BACOD',
            'BCT',
            'BCOT',
            'BCOD',
            'BAC',
            'COBAC',
    
            // Kampret / keparat
            'KAMP',
            'KMPR',
            'KMPRT',
            'KAMPRET',
            'KEPAR',
            'KPRT',
            'KEPRT',
            'KEPARAT',
    
            // Binatang sebagai makian
            'BABI',
            'BAB1',
            'BBI',
            'BABIK',
            'MONY',
            'MNYT',
            'MONYET',
            'KNYK',
            'KUNYUK',
            'BANGKE',
            'BGKE',
            'BNGK',
            'BANGK',
            'BANGKAI',
    
            // Alat kelamin dan istilah seksual
            'KONT',
            'KON',
            'KNTL',
            'KNT',
            'KNTOL',
            'KONTOL',
            'KTL',
            'K0NT',
            'K0NT0L',
            'MEM',
            'MEME',
            'MEMEK',
            'MMK',
            'MEK',
            'MEKI',
            'MEKII',
            'PEK',
            'PEPEK',
            'PPK',
            'P3P3K',
            'PELER',
            'PELR',
            'PLER',
            'PLR',
            'PELI',
            'PLIR',
            'TITIT',
            'TTIT',
            'TITD',
            'TITID',
            'TETEK',
            'TETE',
            'TTK',
            'TOKET',
            'TOKT',
            'TOKE',
            'TKT',
            'PANTAT',
            'PANT',
            'PNTT',
            'PNT',
            'JEMBUT',
            'JEMBOT',
            'JEMB',
            'JMBT',
            'JMB',
            'JMBOT',
            'ITIL',
            'ITL',
            'KINTIL',
            'KNTIL',
            'TEMPEK',
            'TEMPIK',
            'TMPK',
    
            // Aktivitas / konten seksual
            'COLI',
            'COL',
            'COLY',
            'CROT',
            'CROTT',
            'CROOT',
            'NGOC',
            'NGCK',
            'NGOCOK',
            'NGNT',
            'NGNTOT',
            'NGTOT',
            'NGENT',
            'NGENTOT',
            'ENTOT',
            'ENTT',
            'EWE',
            'EWEK',
            'EWK',
            'BOKEP',
            'BOKP',
            'BKP',
            'BOK3P',
            'BUGIL',
            'BGL',
            'MESUM',
            'MSM',
            'JABLAY',
            'JABL',
            'JBLY',
            'LONTE',
            'LNT',
            'LNTE',
            'LON',
            'PECUN',
            'PCN',
            'SUNDAL',
            'SNDL',
            'SUNDEL',
            'PSK',
    
            // Kotoran
            'TAI',
            'TAIK',
            'TAEK',
            'TAE',
            'TAEE',
            'TAHI',
            'TELEK',
            'TLK',
            'EEQ',
            'EEKK',
    
            /*
                * Daerah / slang
                */
    
            // Jawa dan sekitarnya
            'JANCOK',
            'JANCUK',
            'JANCEK',
            'JANC',
            'JNC',
            'JNCK',
            'JNCOK',
            'JNCUK',
            'JCK',
            'COK',
            'COKK',
            'CUK',
            'CUKK',
            'NDA',
            'NDAS',
            'NDASMU',
            'RAIM',
            'RAIMU',
            'MATAMU',
            'MATMU',
            'DIANC',
            'DIAMPUT',
            'GATEL',
            'GATHEL',
            'WEDUS',
            'WDS',
            'PEKOK',
            'PKOK',
            'KOPLAK',
            'KPLK',
    
            // Sunda dan lainnya
            'KANJOT',
            'KANJO',
            'KNJT',
            'KNJO',
            'GOBLOG',
            'GBLG',
            'BANGOR',
            'BGR',
            'CIBAI',
            'CIBAY',
            'CBAI',
            'CIB',
            'KIMAK',
            'KMAK',
            'KMK',
            'PUKI',
            'PUKIM',
            'PUKIMA',
            'PKIM',
            'PKMK',
            'PANTEK',
            'PNTK',
            'PANTE',
            'PAPMA',
            'PPMA',
            'CAPOK',
            'CPK',
    
            /*
                * English
                */
    
            // Profanity
            'FUCK',
            'FCK',
            'FUK',
            'FUKK',
            'FCUK',
            'FACK',
            'FUCC',
            'FUUK',
            'FUX',
            'FCKU',
            'FUKU',
            'FU',
            'MF',
            'MFER',
            'MFKR',
            'MTHRF',
            'SHIT',
            'SHT',
            'SHTS',
            'SH1T',
            'SHYT',
            'SHITE',
            'BULLSHIT',
            'BSHT',
            'BS',
            'DAMN',
            'DMN',
            'HELL',
            'CRAP',
            'CRUD',
            'ARSE',
            'ARSED',
            'ASS',
            'ASSH',
            'ASSHOLE',
            'ASHL',
            'A55',
            'BIATCH',
            'BITCH',
            'BTCH',
            'B1TCH',
            'BICH',
            'B1CH',
            'TWAT',
            'TWT',
            'WANK',
            'WNKR',
            'WANKER',
            'PRICK',
            'PRCK',
            'JERK',
            'SCUM',
            'DUMB',
            'DUMBF',
            'IDIOT',
            'IDOT',
            'MORON',
    
            // Vulgar / seksual
            'ANAL',
            'ANUS',
            'BUTT',
            'BOOTY',
            'BOOB',
            'BOOBS',
            'BOOBY',
            'TIT',
            'TITS',
            'TITT',
            'T1TS',
            'COCK',
            'COCKS',
            'CCK',
            'C0CK',
            'DICK',
            'DICKS',
            'DCK',
            'D1CK',
            'PENIS',
            'PEN1S',
            'PUSSY',
            'PUSI',
            'PUS',
            'PSSY',
            'PUSSY',
            'CUNT',
            'CNTS',
            'CNT',
            'CUNTS',
            'VAG',
            'VAGI',
            'VAGINA',
            'JIZZ',
            'JIZ',
            'J1ZZ',
            'CUM',
            'CUMM',
            'SEMEN',
            'SMN',
            'PORN',
            'PRN',
            'P0RN',
            'PORNO',
            'NUDE',
            'NUDES',
            'NAKED',
            'N00D',
            'SEX',
            'SEXY',
            'S3X',
            'S3XY',
            'SLUT',
            'SLTS',
            'SLT',
            'WHORE',
            'WHR',
            'HOE',
            'HOES',
            'SKANK',
            'MILF',
            'DILF',
            'PIMP',
            'KINK',
            'KINKY',
            'HORNY',
            'HRNY',
            'RAPE',
            'RAPED',
            'RAPIST',
    
            // Penghinaan berbasis ras / orientasi
            'FAG',
            'FAGS',
            'FAGG',
            'FAGOT',
            'FAGGOT',
            'NIGG',
            'NIGGA',
            'NIGGER',
            'N1GG',
            'N1GGA',
            'N1GGER',
            'N1GA',
            'NIGR',
    
            /*
                * Singkatan chat
                */
            'STFU',
            'GTFO',
            'WTF',
            'WTFF',
            'WTH',
            'OMFG',
            'LMFAO',
            'LMAO',
            'ROFL',
            'FFS',
            'POS',
            'SOB',
            'KYS',
            'FML',
            'ASF',
            'NSFW',
        ];
    }

    /**
     * Extra sensitif untuk dokumen resmi (slur, hate, seksual, obat, ancaman singkat).
     * Sengaja tidak memasukkan kata terlalu generik (DIE, KILL, HATE) agar false positive turun.
     *
     * @return string[]
     */
    private static function officialSensitive(): array
    {
        return [
            // hate / slur tambahan
            'COON', 'SPIC', 'KIKE', 'CHINK', 'GOOK', 'NEGRO', 'DARKY', 'PAKI',
            'KAFIR', 'KFR', 'MUNAFI', 'YAHUDI',
            // seksual / eksploitasi
            'PEDO', 'PEDO1', 'MOLEST', 'LOLI', 'LOLIC', 'SHOTA',
            'TRNY', 'SHEMAL', 'HERMAP',
            // slang EN dokumen
            'THOT', 'SKANK', 'SIMP', 'FKU', 'PHUCK', 'BYTCH', 'SHYT', 'A55',
            'CUM', 'JIZ', 'DILF',
            // obat
            'METH', 'WEED', 'DOPE', 'CRACK', 'GANJA', 'SABU', 'PUTAW',
            // Indo dokumen-sensitif
            'ONANI', 'ONANY', 'TOBRUT', 'TOBRU', 'BENCON', 'BNCNG', 'WARIA',
            'LESBI', 'LESB', 'HOMO', 'HAMO', 'AJINX', 'NJR', 'JNX', 'KOPLA',
            'KYS', 'NSFW',
            // ancaman singkat eksplisit (bukan DIE/KILL generik)
            'KYS', 'KYSO',
            // sensitif dokumen Indo
            'SARA', 'SARA1', 'RASIS', 'RASIAL',
        ];
    }
}

