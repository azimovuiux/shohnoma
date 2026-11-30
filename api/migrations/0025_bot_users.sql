-- Telegram support bot foydalanuvchilari: profil ma’lumotlari (admin → «Bot foydalanuvchilari»)
-- Birinchi yozgan vaqt = created_at, oxirgi = last_at (mavjud ustunlar). Eski qatorlar ishlayveradi (hammasi NULL bo‘lishi mumkin).
ALTER TABLE `chat_sessions` ADD COLUMN `tg_user_id` varchar(32) NULL;
--> statement-breakpoint
ALTER TABLE `chat_sessions` ADD COLUMN `tg_first_name` varchar(64) NULL;
--> statement-breakpoint
ALTER TABLE `chat_sessions` ADD COLUMN `tg_last_name` varchar(64) NULL;
--> statement-breakpoint
ALTER TABLE `chat_sessions` ADD COLUMN `tg_lang` varchar(16) NULL;
--> statement-breakpoint
-- Telefon qayerdan: 'telegram' — mijoz botda o‘zi yuborgan, 'site' — saytdagi hisobidan (users)
ALTER TABLE `chat_sessions` ADD COLUMN `phone_source` varchar(16) NULL;
--> statement-breakpoint
-- Bot oxirgi marta telefon raqam so‘ragan vaqt (kuniga ko‘pi bilan 1 marta so‘raladi)
ALTER TABLE `chat_sessions` ADD COLUMN `phone_asked_at` datetime NULL;
--> statement-breakpoint
-- Saytdagi hisob (users.id) — telegram_id yoki telefon bo‘yicha topilgan bo‘lsa
ALTER TABLE `chat_sessions` ADD COLUMN `user_id` varchar(32) NULL;
--> statement-breakpoint
-- Shaxsiy chatda chat id = Telegram user id
UPDATE `chat_sessions` SET `tg_user_id` = `tg_chat_id` WHERE `tg_chat_id` IS NOT NULL AND `tg_user_id` IS NULL;
--> statement-breakpoint
-- Hozirgacha bot sessiyasidagi telefon faqat saytdagi hisobdan olingan
UPDATE `chat_sessions` SET `phone_source` = 'site' WHERE `tg_chat_id` IS NOT NULL AND `phone` <> '' AND `phone_source` IS NULL;
--> statement-breakpoint
CREATE INDEX `chat_sessions_last` ON `chat_sessions` (`last_at`);
