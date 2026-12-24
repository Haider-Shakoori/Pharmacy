<?php

namespace App\Support;

final class PharmacyInvitationText
{
    public static function render(string $locale, string $pharmacy, string $login, string $setup, string $username = ''): string
    {
        $pharmacy = trim(preg_replace('/[\r\n\t]+/u', ' ', $pharmacy));

        return match ($locale) {
            'fa' => "💊 *درملتون | Darmaltoon*\n━━━━━━━━━━━━━━\n\n🎉 *به درملتون خوش آمدید!*\n\nحساب دواخانه شما آماده استفاده است.\n\n🏥 *دواخانه:* {$pharmacy}\n👤 *نام کاربری:* {$username}\n\n🔐 *فعال‌سازی حساب*\nبرای ایجاد رمز عبور امن خود روی لینک زیر بزنید:\n{$setup}\n\n🌐 *صفحه ورود:*\n{$login}\n\n⏳ *اعتبار لینک:* ۳۰ دقیقه\n🔒 این لینک خصوصی است؛ آن را با کسی شریک نسازید.\n\nبا احترام،\n*تیم پشتیبانی درملتون*\n━━━━━━━━━━━━━━\n_پیام رسمی راه‌اندازی حساب درملتون_",
            'ps' => "💊 *درملتون | Darmaltoon*\n━━━━━━━━━━━━━━\n\n🎉 *درملتون ته ښه راغلاست!*\n\nستاسو د درملتون حساب کارولو ته چمتو دی.\n\n🏥 *درملتون:* {$pharmacy}\n👤 *کارن نوم:* {$username}\n\n🔐 *د حساب فعالول*\nد خپل خوندي پټنوم د جوړولو لپاره لاندې لینک پرانیزئ:\n{$setup}\n\n🌐 *د ننوتلو پاڼه:*\n{$login}\n\n⏳ *د لینک اعتبار:* ۳۰ دقیقې\n🔒 دا لینک شخصي دی؛ له نورو سره یې مه شریکوئ.\n\nپه درنښت،\n*د درملتون ملاتړ ټیم*\n━━━━━━━━━━━━━━\n_د درملتون د حساب د فعالولو رسمي پیغام_",
            default => "💊 *DARMALTOON*\n━━━━━━━━━━━━━━\n\n🎉 *Welcome to Darmaltoon!*\n\nYour pharmacy account is ready. Welcome to the Darmaltoon pharmacy management platform.\n\n🏥 *Pharmacy:* {$pharmacy}\n👤 *Username:* {$username}\n\n🔐 *Activate your account*\nCreate your secure password using this private link:\n{$setup}\n\n🌐 *Your login page:*\n{$login}\n\n⏳ *Link expires in:* 30 minutes\n🔒 For your security, never share this link.\n\nWarm regards,\n*Darmaltoon Support Team*\n━━━━━━━━━━━━━━\n_Official Darmaltoon account setup message_",
        };
    }
}
