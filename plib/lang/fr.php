<?php

/**
 * French for the texts only this extension has (the shared pages bring their own file). The English text is
 * the key, exactly as it stands in the code; {name} placeholders stay as they are.
 * tools/i18n-check.py compares this file with the code.
 */
return [
    'Order, install and renew SSL certificates with a certificate token.' => 'Commandez, installez et renouvelez des certificats SSL avec un jeton de certificat.',
    'Not available' => 'Non disponible',
    'SSL certificates are not part of your hosting plan, or there is no website in it yet.' => 'Les certificats SSL ne font pas partie de votre offre d\'hébergement, ou elle ne contient pas encore de site web.',
    'HSTS cannot be switched on for a test certificate: browsers do not trust it and would lock visitors out.' => 'HSTS ne peut pas être activé pour un certificat de test : les navigateurs ne lui font pas confiance et bloqueraient les visiteurs.',
    'Plesk did not make the change' => 'Plesk n\'a pas effectué la modification',
    'Try it in the website\'s own settings in Plesk (Hosting, or SSL/TLS Certificates), or ask your hosting provider.' => 'Essayez dans les paramètres du site web dans Plesk (Hébergement, ou Certificats SSL/TLS), ou adressez-vous à votre hébergeur.',
    'Browsers that visit {name} now remember for six months to use HTTPS only.' => 'Les navigateurs qui visitent {name} retiennent désormais pendant six mois de n\'utiliser que HTTPS.',
    'HSTS is off for {name}. A browser that already remembered it learns that on its next visit.' => 'HSTS est désactivé pour {name}. Un navigateur qui l\'avait déjà retenu l\'apprend à sa prochaine visite.',
    'Visitors who open http://{name} are sent to https:// now.' => 'Les visiteurs qui ouvrent http://{name} sont désormais envoyés vers https://.',
    '{name} can be opened over http:// again.' => '{name} peut de nouveau être ouvert en http://.',
    'HSTS is on' => 'HSTS est activé',
    'HSTS is off' => 'HSTS est désactivé',
    'The redirect is on' => 'La redirection est activée',
    'The certificate makes HTTPS possible; these two switches make visitors use it. They are Plesk\'s own settings of the website and can also be changed in its hosting and SSL/TLS settings.' => 'Le certificat rend HTTPS possible ; ces deux réglages font en sorte que les visiteurs l\'utilisent. Ce sont des paramètres du site web dans Plesk, modifiables aussi dans ses paramètres d\'hébergement et SSL/TLS.',
    'Redirect from HTTP to HTTPS:' => 'Redirection de HTTP vers HTTPS :',
    'Switch HSTS off' => 'Désactiver HSTS',
    'Switch HSTS on' => 'Activer HSTS',
    'Redirect:' => 'Redirection :',
    'a visitor who opens the http:// address is sent to https://.' => 'un visiteur qui ouvre l\'adresse http:// est envoyé vers https://.',
    'browsers remember for six months that this website must be opened over HTTPS and refuse to open it any other way, also when the certificate has run out. Switch HSTS on only when every page of the website works over HTTPS; switching it off later reaches a browser only on its next visit.' => 'les navigateurs retiennent pendant six mois que ce site web doit être ouvert en HTTPS et refusent de l\'ouvrir autrement, même lorsque le certificat a expiré. N\'activez HSTS que si toutes les pages du site fonctionnent en HTTPS ; le désactiver plus tard n\'atteint un navigateur qu\'à sa prochaine visite.',
    'This is a test certificate that browsers do not trust, so HSTS cannot be switched on for it here.' => 'Il s\'agit d\'un certificat de test auquel les navigateurs ne font pas confiance ; HSTS ne peut donc pas être activé ici.',
    '"Keep websites secured" is switched on in Plesk' => '« Garder les sites web sécurisés » est activé dans Plesk',
    'It is a feature of Plesk (SSL It!) for {names}. While this certificate is valid it is left alone. Should it run out or be removed, Plesk may put a free certificate from Let\'s Encrypt on the website; this page then shows that and lets you put this one back.' => 'C\'est une fonction de Plesk (SSL It!) pour {names}. Tant que ce certificat est valide, il n\'y est pas touché. S\'il expire ou est supprimé, Plesk peut installer un certificat gratuit de Let\'s Encrypt sur le site web ; cette page l\'indique alors et vous permet de remettre celui-ci.',
    'This domain is not one of your websites.' => 'Ce domaine ne fait pas partie de vos sites web.',
    'The private key of this certificate could not be read.' => 'La clé privée de ce certificat n\'a pas pu être lue.',
    'The private key could not be created.' => 'La clé privée n\'a pas pu être créée.',
    'The private key is no longer in Plesk.' => 'La clé privée n\'est plus dans Plesk.',
    'The folder of this website could not be found.' => 'Le dossier de ce site web est introuvable.',
    'The DNS zone of this domain is not kept in Plesk.' => 'La zone DNS de ce domaine n\'est pas gérée dans Plesk.',
    'Plesk could not add the DNS record. Please add it under Hosting & DNS, DNS Settings.' => 'Plesk n\'a pas pu ajouter l\'enregistrement DNS. Veuillez l\'ajouter sous Hébergement et DNS, Paramètres DNS.',
    'Plesk could not put the certificate on the website.' => 'Plesk n\'a pas pu installer le certificat sur le site web.',
    'Plesk could not put the certificate on webmail.' => 'Plesk n\'a pas pu installer le certificat sur le webmail.',
    'Plesk could not put the certificate on mail.' => 'Plesk n\'a pas pu installer le certificat sur la messagerie.',
    'Plesk did not accept the certificate data.' => 'Plesk n\'a pas accepté les données du certificat.',
    'Plesk did not keep the new private key.' => 'Plesk n\'a pas conservé la nouvelle clé privée.',
    'This entry has no certificate yet, so the website cannot use it.' => 'Cette entrée n\'a pas encore de certificat ; le site web ne peut donc pas l\'utiliser.',
    'This entry has no certificate yet.' => 'Cette entrée n\'a pas encore de certificat.',
    'The extension cannot write to its own folder.' => 'L\'extension ne peut pas écrire dans son propre dossier.',
];
