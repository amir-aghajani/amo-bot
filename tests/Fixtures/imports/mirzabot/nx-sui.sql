SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS=0;
SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';

DROP TABLE IF EXISTS `category`;
CREATE TABLE `category` (
  `id` int(6) unsigned NOT NULL AUTO_INCREMENT,
  `remark` varchar(500) NOT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

INSERT INTO `category` (`id`,`remark`,`display_order`) VALUES
('1','ماهانه','1');

DROP TABLE IF EXISTS `config`;
CREATE TABLE `config` (
  `scope` varchar(20) NOT NULL,
  `name` varchar(191) NOT NULL,
  `value` mediumtext DEFAULT NULL,
  PRIMARY KEY (`scope`,`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `config` (`scope`,`name`,`value`) VALUES
('setting','Bot_Status','botstatuson');

DROP TABLE IF EXISTS `invoice`;
CREATE TABLE `invoice` (
  `id_invoice` varchar(200) NOT NULL,
  `id_user` varchar(200) DEFAULT NULL,
  `username` varchar(200) DEFAULT NULL,
  `Service_location` varchar(200) DEFAULT NULL,
  `time_sell` varchar(200) DEFAULT NULL,
  `name_product` varchar(200) DEFAULT NULL,
  `price_product` varchar(200) DEFAULT NULL,
  `Volume` varchar(200) DEFAULT NULL,
  `Service_time` varchar(200) DEFAULT NULL,
  `uuid` text DEFAULT NULL,
  `note` varchar(500) DEFAULT NULL,
  `user_info` text DEFAULT NULL,
  `bottype` varchar(200) DEFAULT NULL,
  `refral` varchar(100) DEFAULT NULL,
  `time_cron` varchar(100) DEFAULT NULL,
  `notifctions` text NOT NULL,
  `Status` varchar(200) DEFAULT NULL,
  `id_payment` varchar(20) DEFAULT NULL,
  `payable_amount` varchar(20) DEFAULT NULL,
  `discount_code` varchar(200) DEFAULT NULL,
  PRIMARY KEY (`id_invoice`),
  KEY `idx_invoice_id_user` (`id_user`(100)),
  KEY `idx_invoice_username` (`username`(150)),
  KEY `idx_invoice_status` (`Status`(100)),
  KEY `idx_invoice_location` (`Service_location`(150)),
  KEY `idx_invoice_id_payment` (`id_payment`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `invoice` (`id_invoice`,`id_user`,`username`,`Service_location`,`time_sell`,`name_product`,`price_product`,`Volume`,`Service_time`,`uuid`,`note`,`user_info`,`bottype`,`refral`,`time_cron`,`notifctions`,`Status`,`id_payment`,`payable_amount`,`discount_code`) VALUES
('nx7k2m','5023456781','ali_nx','Nexora-DE','1731400000','یک ماهه ۳۰ گیگ','150000','30','30',NULL,NULL,NULL,NULL,NULL,NULL,'{\"volume\":false,\"time\":false}','active',NULL,NULL,NULL),
('su8p3q','5023456782','neda_sui','SUI-FR','1731500000','یک ماهه ۳۰ گیگ','150000','30','30',NULL,NULL,NULL,NULL,NULL,NULL,'{\"volume\":false,\"time\":false}','active',NULL,NULL,NULL);

DROP TABLE IF EXISTS `marzban_panel`;
CREATE TABLE `marzban_panel` (
  `id` int(6) unsigned NOT NULL AUTO_INCREMENT,
  `code_panel` varchar(200) DEFAULT NULL,
  `name_panel` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `status` varchar(500) DEFAULT NULL,
  `url_panel` varchar(2000) DEFAULT NULL,
  `username_panel` varchar(200) DEFAULT NULL,
  `password_panel` text CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `agent` varchar(200) DEFAULT NULL,
  `sublink` varchar(500) DEFAULT NULL,
  `config` varchar(500) DEFAULT NULL,
  `MethodUsername` varchar(700) DEFAULT NULL,
  `TestAccount` varchar(100) DEFAULT NULL,
  `limit_panel` varchar(100) DEFAULT NULL,
  `namecustom` varchar(100) DEFAULT NULL,
  `Methodextend` varchar(100) DEFAULT NULL,
  `conecton` varchar(100) DEFAULT NULL,
  `linksubx` varchar(1000) DEFAULT NULL,
  `inboundid` varchar(100) DEFAULT NULL,
  `type` varchar(100) DEFAULT NULL,
  `inboundstatus` varchar(100) DEFAULT NULL,
  `hosts` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`hosts`)),
  `inbound_deactive` varchar(100) DEFAULT NULL,
  `time_usertest` varchar(100) DEFAULT NULL,
  `val_usertest` varchar(100) DEFAULT NULL,
  `secret_code` varchar(200) DEFAULT NULL,
  `priceChangeloc` varchar(200) DEFAULT NULL,
  `priceextravolume` varchar(500) DEFAULT NULL,
  `pricecustomvolume` varchar(500) DEFAULT NULL,
  `pricecustomtime` varchar(500) DEFAULT NULL,
  `priceextratime` varchar(500) DEFAULT NULL,
  `mainvolume` varchar(500) DEFAULT NULL,
  `maxvolume` varchar(500) DEFAULT NULL,
  `maintime` varchar(500) DEFAULT NULL,
  `maxtime` varchar(500) DEFAULT NULL,
  `status_extend` varchar(100) DEFAULT NULL,
  `datelogin` text DEFAULT NULL,
  `proxies` text DEFAULT NULL,
  `inbounds` text DEFAULT NULL,
  `subvip` varchar(60) DEFAULT NULL,
  `changeloc` varchar(60) DEFAULT NULL,
  `on_hold_test` varchar(60) NOT NULL,
  `customvolume` text DEFAULT NULL,
  `hide_user` text DEFAULT NULL,
  `version_panel` varchar(60) DEFAULT NULL,
  `display_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_panel_name` (`name_panel`(150)),
  KEY `idx_panel_code` (`code_panel`(100))
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `marzban_panel` (`id`,`code_panel`,`name_panel`,`status`,`url_panel`,`username_panel`,`password_panel`,`agent`,`sublink`,`config`,`MethodUsername`,`TestAccount`,`limit_panel`,`namecustom`,`Methodextend`,`conecton`,`linksubx`,`inboundid`,`type`,`inboundstatus`,`hosts`,`inbound_deactive`,`time_usertest`,`val_usertest`,`secret_code`,`priceChangeloc`,`priceextravolume`,`pricecustomvolume`,`pricecustomtime`,`priceextratime`,`mainvolume`,`maxvolume`,`maintime`,`maxtime`,`status_extend`,`datelogin`,`proxies`,`inbounds`,`subvip`,`changeloc`,`on_hold_test`,`customvolume`,`hide_user`,`version_panel`,`display_order`) VALUES
('1','n7x1','Nexora-DE','active','https://nx.mirzashop.example.com:28431/Sx8Kp','null','nxt_MirzaFixtureNexoraToken_0123456789abcdef','all','onsublink','offconfig','numericIdRandom','ONTestAccount','unlimited','vpn','resetVolumeTime','offconecton','https://nx.mirzashop.example.com:28431/Sx8Kp','1','nexora','offinbounddisable',NULL,'0','1','100',NULL,'0','{\"f\":\"0\",\"n\":\"0\",\"n2\":\"0\"}','{\"f\":\"0\",\"n\":\"0\",\"n2\":\"0\"}','{\"f\":\"0\",\"n\":\"0\",\"n2\":\"0\"}','{\"f\":\"0\",\"n\":\"0\",\"n2\":\"0\"}','{\"f\":\"1\",\"n\":\"1\",\"n2\":\"1\"}','{\"f\":\"1000\",\"n\":\"1000\",\"n2\":\"1000\"}','{\"f\":\"1\",\"n\":\"1\",\"n2\":\"1\"}','{\"f\":\"365\",\"n\":\"365\",\"n2\":\"365\"}','on_extend',NULL,NULL,NULL,'offsubvip','offchangeloc','1','{\"f\":\"0\",\"n\":\"0\",\"n2\":\"0\"}',NULL,'0','1'),
('2','s2u9','SUI-FR','active','https://sui.mirzashop.example.com:2095/app','null','MirzaFixtureSuiToken0123456789Ab','all','onsublink','offconfig','numericIdRandom','ONTestAccount','unlimited','vpn','resetVolumeTime','offconecton','https://sui.mirzashop.example.com:2095/app','1','s_ui','offinbounddisable',NULL,'0','1','100',NULL,'0','{\"f\":\"0\",\"n\":\"0\",\"n2\":\"0\"}','{\"f\":\"0\",\"n\":\"0\",\"n2\":\"0\"}','{\"f\":\"0\",\"n\":\"0\",\"n2\":\"0\"}','{\"f\":\"0\",\"n\":\"0\",\"n2\":\"0\"}','{\"f\":\"1\",\"n\":\"1\",\"n2\":\"1\"}','{\"f\":\"1000\",\"n\":\"1000\",\"n2\":\"1000\"}','{\"f\":\"1\",\"n\":\"1\",\"n2\":\"1\"}','{\"f\":\"365\",\"n\":\"365\",\"n2\":\"365\"}','on_extend',NULL,NULL,NULL,'offsubvip','offchangeloc','1','{\"f\":\"0\",\"n\":\"0\",\"n2\":\"0\"}',NULL,'0','2');

DROP TABLE IF EXISTS `product`;
CREATE TABLE `product` (
  `id` int(6) unsigned NOT NULL AUTO_INCREMENT,
  `code_product` varchar(200) DEFAULT NULL,
  `name_product` varchar(1000) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `price_product` varchar(2000) DEFAULT NULL,
  `Volume_constraint` varchar(2000) DEFAULT NULL,
  `Location` varchar(200) DEFAULT NULL,
  `Service_time` varchar(200) DEFAULT NULL,
  `agent` varchar(100) DEFAULT NULL,
  `note` text DEFAULT NULL,
  `data_limit_reset` varchar(200) DEFAULT NULL,
  `one_buy_status` varchar(20) NOT NULL,
  `inbounds` text DEFAULT NULL,
  `proxies` text DEFAULT NULL,
  `category` varchar(400) DEFAULT NULL,
  `hide_panel` text NOT NULL,
  `status_product` varchar(20) NOT NULL DEFAULT 'active',
  `display_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_product_code` (`code_product`(50)),
  KEY `idx_product_location` (`Location`(100))
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `product` (`id`,`code_product`,`name_product`,`price_product`,`Volume_constraint`,`Location`,`Service_time`,`agent`,`note`,`data_limit_reset`,`one_buy_status`,`inbounds`,`proxies`,`category`,`hide_panel`,`status_product`,`display_order`) VALUES
('1','p3m0','یک ماهه ۳۰ گیگ','150000','30','/all','30','f','','no_reset','0',NULL,NULL,'ماهانه','{}','active','1');

DROP TABLE IF EXISTS `user`;
CREATE TABLE `user` (
  `id` varchar(500) NOT NULL,
  `limit_usertest` int(100) NOT NULL,
  `roll_Status` tinyint(1) NOT NULL,
  `username` varchar(500) NOT NULL,
  `Processing_value` text NOT NULL,
  `Processing_value_one` text NOT NULL,
  `Processing_value_tow` text NOT NULL,
  `Processing_value_four` text NOT NULL,
  `step` varchar(500) NOT NULL,
  `description_blocking` text DEFAULT NULL,
  `number` varchar(300) NOT NULL,
  `Balance` int(255) NOT NULL,
  `User_Status` varchar(500) NOT NULL,
  `pagenumber` int(10) NOT NULL,
  `message_count` varchar(100) NOT NULL,
  `last_message_time` varchar(100) NOT NULL,
  `agent` varchar(100) NOT NULL,
  `affiliatescount` varchar(100) NOT NULL,
  `affiliates` varchar(100) NOT NULL,
  `namecustom` varchar(300) NOT NULL,
  `number_username` varchar(300) NOT NULL,
  `register` varchar(100) NOT NULL,
  `verify` varchar(100) NOT NULL,
  `cardpayment` varchar(100) NOT NULL,
  `codeInvitation` varchar(100) DEFAULT NULL,
  `pricediscount` varchar(100) DEFAULT '0',
  `maxbuyagent` varchar(100) DEFAULT '0',
  `joinchannel` varchar(100) DEFAULT '0',
  `checkstatus` varchar(50) DEFAULT '0',
  `bottype` text DEFAULT NULL,
  `score` int(255) DEFAULT 0,
  `limitchangeloc` varchar(50) DEFAULT '0',
  `status_cron` varchar(20) DEFAULT '1',
  `expire` varchar(100) DEFAULT NULL,
  `token` varchar(100) DEFAULT NULL,
  `hide_mini_app_instruction` varchar(20) DEFAULT NULL,
  `lang` varchar(5) DEFAULT NULL,
  `low_balance_alert_sent` tinyint(1) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_affiliates` (`affiliates`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `user` (`id`,`limit_usertest`,`roll_Status`,`username`,`Processing_value`,`Processing_value_one`,`Processing_value_tow`,`Processing_value_four`,`step`,`description_blocking`,`number`,`Balance`,`User_Status`,`pagenumber`,`message_count`,`last_message_time`,`agent`,`affiliatescount`,`affiliates`,`namecustom`,`number_username`,`register`,`verify`,`cardpayment`,`codeInvitation`,`pricediscount`,`maxbuyagent`,`joinchannel`,`checkstatus`,`bottype`,`score`,`limitchangeloc`,`status_cron`,`expire`,`token`,`hide_mini_app_instruction`,`lang`,`low_balance_alert_sent`) VALUES
('5023456781','1','1','ali_rahimi','none','','','','home',NULL,'none','0','Active','1','6','1731400000','f','0','0','none','100','1731300000','1','1',NULL,'0','0','0','0','0','0','0','1',NULL,NULL,'0','fa','0'),
('5023456782','1','1','neda_moradi','none','','','','home',NULL,'none','0','Active','1','4','1731500000','f','0','0','none','100','1731350000','1','1',NULL,'0','0','0','0','0','0','0','1',NULL,NULL,'0','fa','0');

SET FOREIGN_KEY_CHECKS=1;
