-- Goodies: how an order was sent (courier + AWB, or by hand).

ALTER TABLE `redemptions`
  ADD COLUMN `delivery_method` enum('courier','hand') DEFAULT NULL AFTER `status`,
  ADD COLUMN `courier` varchar(60) DEFAULT NULL AFTER `delivery_method`,
  ADD COLUMN `awb` varchar(80) DEFAULT NULL AFTER `courier`,
  ADD COLUMN `tracking_url` varchar(500) DEFAULT NULL AFTER `awb`,
  ADD COLUMN `handover_note` varchar(255) DEFAULT NULL AFTER `tracking_url`,
  ADD COLUMN `dispatched_by` varchar(255) DEFAULT NULL AFTER `handover_note`,
  ADD COLUMN `dispatched_at` datetime DEFAULT NULL AFTER `dispatched_by`,
  ADD COLUMN `email_sent_at` datetime DEFAULT NULL AFTER `dispatched_at`;
