-- Support guruhi — Telegram mavzulari (Topics): har bir suhbatga alohida mavzu
-- tg_thread_chat — mavzu qaysi admin guruhda ochilgan (guruh almashsa eski mavzu ishlatilmaydi)
ALTER TABLE `chat_sessions` ADD COLUMN `tg_thread_id` int NULL;
--> statement-breakpoint
ALTER TABLE `chat_sessions` ADD COLUMN `tg_thread_chat` varchar(32) NULL;
--> statement-breakpoint
-- Mavzuning hozirgi nomi (ism/telefon o‘zgarsa — qayta nomlanadi)
ALTER TABLE `chat_sessions` ADD COLUMN `tg_thread_name` varchar(128) NULL;
--> statement-breakpoint
-- 1 — mavzu /yopish bilan yopilgan (mijoz yozsa qayta ochiladi)
ALTER TABLE `chat_sessions` ADD COLUMN `tg_thread_closed` tinyint NOT NULL DEFAULT 0;
--> statement-breakpoint
-- Mavzu boshidagi (pin qilingan) mijoz kartochkasi xabari — ma’lumot o‘zgarsa tahrirlanadi
ALTER TABLE `chat_sessions` ADD COLUMN `tg_card_msg_id` int NULL;
--> statement-breakpoint
CREATE INDEX `chat_sessions_thread` ON `chat_sessions` (`tg_thread_chat`, `tg_thread_id`);
