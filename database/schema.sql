
/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `activity_log` (
  `activity_log_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `action` varchar(50) NOT NULL,
  `target_type` varchar(30) DEFAULT NULL,
  `target_id` int(11) DEFAULT NULL,
  `details` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`activity_log_id`),
  KEY `fk_log_actor` (`user_id`),
  CONSTRAINT `fk_log_actor` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `authors` (
  `author_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  PRIMARY KEY (`author_id`),
  UNIQUE KEY `uq_authors_name` (`name`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `books` (
  `book_id` int(11) NOT NULL AUTO_INCREMENT,
  `isbn` varchar(20) DEFAULT NULL,
  `title` varchar(150) NOT NULL,
  `author_id` int(11) DEFAULT NULL,
  `genre_id` int(11) DEFAULT NULL,
  `type` enum('sale','rent','both') DEFAULT 'both',
  `price` decimal(10,2) DEFAULT 0.00,
  `rental_per_day` decimal(10,2) DEFAULT 0.00,
  `stock` int(11) DEFAULT 0,
  PRIMARY KEY (`book_id`),
  UNIQUE KEY `isbn` (`isbn`),
  UNIQUE KEY `uq_books_isbn` (`isbn`),
  KEY `fk_books_genre` (`genre_id`),
  KEY `fk_books_author` (`author_id`),
  KEY `idx_books_title` (`title`),
  CONSTRAINT `fk_books_author` FOREIGN KEY (`author_id`) REFERENCES `authors` (`author_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_books_genre` FOREIGN KEY (`genre_id`) REFERENCES `genres` (`genre_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `chk_books_stock` CHECK (`stock` >= 0),
  CONSTRAINT `chk_books_price` CHECK (`price` is null or `price` >= 0),
  CONSTRAINT `chk_books_rate` CHECK (`rental_per_day` is null or `rental_per_day` >= 0),
  CONSTRAINT `chk_books_sale_needs_price` CHECK (`type` = 'rent' or `price` is not null),
  CONSTRAINT `chk_books_rent_needs_rate` CHECK (`type` = 'sale' or `rental_per_day` is not null)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `customer_verifications` (
  `verification_id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) NOT NULL,
  `id_type` varchar(50) NOT NULL,
  `id_file` varchar(255) NOT NULL,
  `id_last4` varchar(4) DEFAULT NULL,
  `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `submitted_at` datetime NOT NULL DEFAULT current_timestamp(),
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `reject_reason` varchar(255) DEFAULT NULL,
  `review_note` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`verification_id`),
  KEY `idx_cv_customer` (`customer_id`,`submitted_at`),
  KEY `idx_cv_status` (`status`),
  KEY `fk_cv_reviewer` (`reviewed_by`),
  CONSTRAINT `fk_cv_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cv_user` FOREIGN KEY (`customer_id`) REFERENCES `users` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `genres` (
  `genre_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  PRIMARY KEY (`genre_id`),
  UNIQUE KEY `uq_genres_name` (`name`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `payments` (
  `payment_id` int(11) NOT NULL AUTO_INCREMENT,
  `sale_id` int(11) DEFAULT NULL,
  `rental_id` int(11) DEFAULT NULL,
  `purpose` enum('sale','rental_fee','deposit','deposit_refund','penalty') NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `method` enum('cash','gcash') NOT NULL,
  `paid_at` datetime NOT NULL DEFAULT current_timestamp(),
  `received_by` int(11) DEFAULT NULL,
  PRIMARY KEY (`payment_id`),
  KEY `fk_payments_sale` (`sale_id`),
  KEY `fk_payments_rental` (`rental_id`),
  KEY `fk_payments_staff` (`received_by`),
  KEY `idx_payments_paid_at` (`paid_at`),
  CONSTRAINT `fk_payments_rental` FOREIGN KEY (`rental_id`) REFERENCES `rentals` (`rental_id`),
  CONSTRAINT `fk_payments_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sales_id`),
  CONSTRAINT `fk_payments_staff` FOREIGN KEY (`received_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `chk_payments_one_target` CHECK (`sale_id` is null <> (`rental_id` is null)),
  CONSTRAINT `chk_payments_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `penalties` (
  `penalty_id` int(11) NOT NULL AUTO_INCREMENT,
  `rental_id` int(11) NOT NULL,
  `penalty_type` enum('late','damaged','lost') NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `status` enum('unpaid','paid') NOT NULL DEFAULT 'unpaid',
  `notes` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`penalty_id`),
  KEY `idx_penalties_rental_status` (`rental_id`,`status`),
  CONSTRAINT `fk_penalties_rental` FOREIGN KEY (`rental_id`) REFERENCES `rentals` (`rental_id`) ON UPDATE CASCADE,
  CONSTRAINT `chk_penalties_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `rentals` (
  `rental_id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) NOT NULL,
  `staff_id` int(11) DEFAULT NULL,
  `book_id` int(11) NOT NULL,
  `days` int(11) NOT NULL,
  `due_date` date GENERATED ALWAYS AS (`date_borrowed` + interval `days` day) STORED,
  `daily_rate` decimal(10,2) NOT NULL,
  `date_borrowed` date NOT NULL,
  `date_returned` date DEFAULT NULL,
  `deposit` decimal(10,2) DEFAULT 0.00,
  `reservation_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`rental_id`),
  UNIQUE KEY `uq_rentals_reservation` (`reservation_id`),
  KEY `fk_rentals_book` (`book_id`),
  KEY `idx_rentals_date_returned` (`date_returned`),
  KEY `fk_rentals_staff` (`staff_id`),
  KEY `fk_rentals_user` (`customer_id`),
  CONSTRAINT `fk_rentals_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`book_id`),
  CONSTRAINT `fk_rentals_reservation` FOREIGN KEY (`reservation_id`) REFERENCES `reservations` (`reservation_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_rentals_staff` FOREIGN KEY (`staff_id`) REFERENCES `users` (`user_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_rentals_user` FOREIGN KEY (`customer_id`) REFERENCES `users` (`user_id`),
  CONSTRAINT `chk_rentals_days` CHECK (`days` > 0),
  CONSTRAINT `chk_rentals_returns` CHECK (`date_returned` is null or `date_returned` >= `date_borrowed`),
  CONSTRAINT `chk_rentals_money` CHECK (`deposit` >= 0 and `daily_rate` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8;
/*!50001 CREATE VIEW `rentals_details_view` AS SELECT
 1 AS `rental_id`,
  1 AS `customer`,
  1 AS `book`,
  1 AS `date_borrowed`,
  1 AS `due_date`,
  1 AS `date_returned`,
  1 AS `days`,
  1 AS `daily_rate`,
  1 AS `deposit` */;
SET character_set_client = @saved_cs_client;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `reservations` (
  `reservation_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `book_id` int(11) NOT NULL,
  `type` enum('rent','buy') NOT NULL,
  `status` enum('pending','ready','fulfilled','cancelled','expired') NOT NULL DEFAULT 'pending',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `handled_by` int(11) DEFAULT NULL,
  PRIMARY KEY (`reservation_id`),
  KEY `idx_reservations_status` (`status`),
  KEY `fk_reservations_handler` (`handled_by`),
  KEY `fk_res_user` (`user_id`),
  KEY `idx_res_book_status` (`book_id`,`status`),
  CONSTRAINT `fk_res_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`book_id`),
  CONSTRAINT `fk_res_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`),
  CONSTRAINT `fk_reservations_handler` FOREIGN KEY (`handled_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `sale_items` (
  `sales_item_id` int(11) NOT NULL AUTO_INCREMENT,
  `sale_id` int(11) NOT NULL,
  `book_id` int(11) NOT NULL,
  `quantity` int(11) NOT NULL,
  `unit_price` decimal(10,2) NOT NULL,
  PRIMARY KEY (`sales_item_id`),
  UNIQUE KEY `uq_sale_items_sale_book` (`sale_id`,`book_id`),
  KEY `fk_sale_items_book` (`book_id`),
  CONSTRAINT `fk_sale_items_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`book_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_sale_items_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`sales_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `chk_sale_items_qty` CHECK (`quantity` > 0),
  CONSTRAINT `chk_sale_items_price` CHECK (`unit_price` >= 0)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `sales` (
  `sales_id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) DEFAULT NULL,
  `staff_id` int(11) DEFAULT NULL,
  `sold_at` datetime DEFAULT current_timestamp(),
  `reservation_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`sales_id`),
  UNIQUE KEY `uq_sales_reservation` (`reservation_id`),
  KEY `fk_sales_staff` (`staff_id`),
  KEY `fk_sales_user` (`customer_id`),
  CONSTRAINT `fk_sales_reservation` FOREIGN KEY (`reservation_id`) REFERENCES `reservations` (`reservation_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_sales_staff` FOREIGN KEY (`staff_id`) REFERENCES `users` (`user_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_sales_user` FOREIGN KEY (`customer_id`) REFERENCES `users` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8;
/*!50001 CREATE VIEW `sales_details_view` AS SELECT
 1 AS `sales_id`,
  1 AS `customer`,
  1 AS `book`,
  1 AS `quantity`,
  1 AS `unit_price`,
  1 AS `line_total`,
  1 AS `sold_at` */;
SET character_set_client = @saved_cs_client;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `settings` (
  `setting_key` varchar(64) NOT NULL,
  `setting_value` varchar(255) NOT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`),
  KEY `fk_settings_user` (`updated_by`),
  CONSTRAINT `fk_settings_user` FOREIGN KEY (`updated_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `users` (
  `user_id` int(11) NOT NULL AUTO_INCREMENT,
  `first_name` varchar(50) NOT NULL DEFAULT '',
  `middle_name` varchar(50) DEFAULT NULL,
  `last_name` varchar(50) NOT NULL DEFAULT '',
  `username` varchar(50) NOT NULL,
  `email` varchar(100) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('customer','staff','admin') NOT NULL DEFAULT 'customer',
  `status` enum('active','suspended') NOT NULL DEFAULT 'active',
  `last_login` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `session_version` int(11) NOT NULL DEFAULT 1,
  `address` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8;
/*!50001 CREATE VIEW `v_customer_verification` AS SELECT
 1 AS `verification_id`,
  1 AS `customer`,
  1 AS `id_type`,
  1 AS `status`,
  1 AS `submitted_at`,
  1 AS `reviewed_by_name`,
  1 AS `reviewed_at` */;
SET character_set_client = @saved_cs_client;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8;
/*!50001 CREATE VIEW `v_rentals` AS SELECT
 1 AS `rental_id`,
  1 AS `customer_id`,
  1 AS `staff_id`,
  1 AS `book_id`,
  1 AS `days`,
  1 AS `due_date`,
  1 AS `daily_rate`,
  1 AS `date_borrowed`,
  1 AS `date_returned`,
  1 AS `deposit`,
  1 AS `reservation_id`,
  1 AS `status` */;
SET character_set_client = @saved_cs_client;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8;
/*!50001 CREATE VIEW `v_sales` AS SELECT
 1 AS `sales_id`,
  1 AS `customer_id`,
  1 AS `staff_id`,
  1 AS `sold_at`,
  1 AS `items`,
  1 AS `total` */;
SET character_set_client = @saved_cs_client;
/*!50001 DROP VIEW IF EXISTS `rentals_details_view`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_general_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
/*!50001 VIEW `rentals_details_view` AS select `r`.`rental_id` AS `rental_id`,concat_ws(' ',`u`.`first_name`,`u`.`middle_name`,`u`.`last_name`) AS `customer`,`b`.`title` AS `book`,`r`.`date_borrowed` AS `date_borrowed`,`r`.`due_date` AS `due_date`,`r`.`date_returned` AS `date_returned`,`r`.`days` AS `days`,`r`.`daily_rate` AS `daily_rate`,`r`.`deposit` AS `deposit` from ((`rentals` `r` join `users` `u` on(`u`.`user_id` = `r`.`customer_id`)) join `books` `b` on(`b`.`book_id` = `r`.`book_id`)) */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;
/*!50001 DROP VIEW IF EXISTS `sales_details_view`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_general_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
/*!50001 VIEW `sales_details_view` AS select `s`.`sales_id` AS `sales_id`,concat_ws(' ',`u`.`first_name`,`u`.`last_name`) AS `customer`,`b`.`title` AS `book`,`si`.`quantity` AS `quantity`,`si`.`unit_price` AS `unit_price`,`si`.`quantity` * `si`.`unit_price` AS `line_total`,`s`.`sold_at` AS `sold_at` from (((`sales` `s` join `sale_items` `si` on(`si`.`sale_id` = `s`.`sales_id`)) join `books` `b` on(`b`.`book_id` = `si`.`book_id`)) left join `users` `u` on(`u`.`user_id` = `s`.`customer_id`)) */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;
/*!50001 DROP VIEW IF EXISTS `v_customer_verification`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_general_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
/*!50001 VIEW `v_customer_verification` AS select `cv`.`verification_id` AS `verification_id`,concat_ws(' ',`u`.`first_name`,`u`.`middle_name`,`u`.`last_name`) AS `customer`,`cv`.`id_type` AS `id_type`,`cv`.`status` AS `status`,`cv`.`submitted_at` AS `submitted_at`,concat_ws(' ',`rv`.`first_name`,`rv`.`last_name`) AS `reviewed_by_name`,`cv`.`reviewed_at` AS `reviewed_at` from ((`customer_verifications` `cv` join `users` `u` on(`u`.`user_id` = `cv`.`customer_id`)) left join `users` `rv` on(`rv`.`user_id` = `cv`.`reviewed_by`)) */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;
/*!50001 DROP VIEW IF EXISTS `v_rentals`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_unicode_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
/*!50001 VIEW `v_rentals` AS select `r`.`rental_id` AS `rental_id`,`r`.`customer_id` AS `customer_id`,`r`.`staff_id` AS `staff_id`,`r`.`book_id` AS `book_id`,`r`.`days` AS `days`,`r`.`due_date` AS `due_date`,`r`.`daily_rate` AS `daily_rate`,`r`.`date_borrowed` AS `date_borrowed`,`r`.`date_returned` AS `date_returned`,`r`.`deposit` AS `deposit`,`r`.`reservation_id` AS `reservation_id`,case when `r`.`date_returned` is not null then 'returned' when `r`.`due_date` < curdate() then 'overdue' else 'active' end AS `status` from `rentals` `r` */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;
/*!50001 DROP VIEW IF EXISTS `v_sales`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_general_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */
/*!50001 VIEW `v_sales` AS select `s`.`sales_id` AS `sales_id`,`s`.`customer_id` AS `customer_id`,`s`.`staff_id` AS `staff_id`,`s`.`sold_at` AS `sold_at`,sum(`si`.`quantity`) AS `items`,sum(`si`.`quantity` * `si`.`unit_price`) AS `total` from (`sales` `s` join `sale_items` `si` on(`si`.`sale_id` = `s`.`sales_id`)) group by `s`.`sales_id`,`s`.`customer_id`,`s`.`staff_id`,`s`.`sold_at` */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

