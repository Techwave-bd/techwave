<?php

namespace App\Services\Automation;

use App\Models\AutomationIntake;
use App\Models\ClientAutomationSetup;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ConversationIntake
{
    private const ORDER = 'order_collection';
    private const BOOKING = 'appointment_booking';

    private const FIELDS = [
        self::ORDER => ['name', 'email', 'phone', 'address', 'product'],
        self::BOOKING => ['name', 'email', 'phone', 'date', 'time'],
    ];

    private const QUESTIONS = [
        'name' => ['What is your full name?', 'আপনার পুরো নাম কী?', 'Apnar puro naam ki?'],
        'email' => ['What is your email address?', 'আপনার ইমেইল ঠিকানা কী?', 'Apnar email address ki?'],
        'phone' => ['What is your phone number?', 'আপনার ফোন নম্বর কী?', 'Apnar phone number ki?'],
        'address' => ['What is your delivery address?', 'আপনার ডেলিভারির ঠিকানা কী?', 'Apnar delivery address ki?'],
        'product' => ['What is the product name?', 'পণ্যের নাম কী?', 'Product er naam ki?'],
        'date' => ['Which date would you like? (YYYY-MM-DD)', 'কোন তারিখে আসতে চান? (YYYY-MM-DD)', 'Kon tarikh e ashte chan? (YYYY-MM-DD)'],
        'time' => ['What time? (HH:MM or 3:30 PM)', 'কয়টার সময়? (HH:MM বা 3:30 PM)', 'Koytay? (HH:MM or 3:30 PM)'],
        'start' => ['Type CANCEL to stop.', 'বন্ধ করতে CANCEL লিখুন।', 'Bondho korte CANCEL likhun.'],
        'cancel' => ['Request cancelled.', 'অনুরোধ বাতিল করা হয়েছে।', 'Request cancel hoyeche.'],
        'invalid' => ['Please check that answer.', 'উত্তরটি যাচাই করুন।', 'Uttor ta check korun.'],
        'review' => ['Reply YES to confirm or CANCEL to start over.', 'নিশ্চিত করতে YES বা বাতিল করতে CANCEL লিখুন।', 'Confirm korte YES ba cancel korte CANCEL likhun.'],
        'busy' => ['That time is unavailable. Choose another date and time.', 'এই সময়টি খালি নেই। অন্য তারিখ ও সময় দিন।', 'Ei time available nei. Onno date ar time din.'],
        'order' => ['Order received', 'অর্ডার গ্রহণ করা হয়েছে', 'Order receive hoyeche'],
        'booking' => ['Appointment booked', 'অ্যাপয়েন্টমেন্ট বুক হয়েছে', 'Appointment book hoyeche'],
    ];

    public function __construct(private ClientAutomation $automation) {}

    private function intent(string $text): ?string
    {
        $text = mb_strtolower(trim($text, " \t\n\r.!।"));
        if (preg_match('/^(?:\/?order|(?:place|make) (?:an |my )?order|(?:i |we )?(?:want|would like|need) to (?:order|buy|place an order)\b.*|(?:ami )?order (?:korte chai|korbo|dibo)|(?:আমি )?অর্ডার (?:করতে চাই|করব|করবো|দিবো)|অর্ডার)$/u', $text)) {
            return self::ORDER;
        }
        if (preg_match('/^(?:\/?book|appointment|book appointment|(?:.*\b)?(?:book|schedule|make) (?:an? |my )?appointment\b.*|(?:ami )?appointment (?:nite chai|book korte chai)|(?:আমি )?অ্যাপয়েন্টমেন্ট(?: নিতে চাই| বুক করতে চাই)?)$/u', $text)) {
            return self::BOOKING;
        }

        return null;
    }

    // Commit the answer and its outgoing prompt together so a queue retry cannot advance two steps.
    public function handle(ClientAutomationSetup $setup, object $message, object $channel, string $text, mixed $action = null): bool
    {
        $intent = $action === null ? $this->intent($text) : $action;
        $drafts = AutomationIntake::where('setup_id', $setup->id)->where('conversation_id', $message->conversation_id)
            ->whereNull('confirmed_at');

        if (! in_array($intent, [self::ORDER, self::BOOKING], true) && ! $drafts->exists()) {
            return false;
        }

        return DB::transaction(function () use ($setup, $message, $channel, $text, $intent, $drafts) {
            $setup = ClientAutomationSetup::lockForUpdate()->find($setup->id);
            $order = $this->automation->eligibleOrder($setup);
            if (! $order || ! DB::table('automation_conversations')->where('id', $message->conversation_id)
                ->where('channel_id', $channel->id)->where('paused', false)->lockForUpdate()->first()
                || ! DB::table('automation_channels')->where('id', $channel->id)->where('enabled', true)
                    ->where('current_connection', true)->where('workspace_id', $channel->workspace_id)->exists()) {
                return true;
            }
            if (DB::table('automation_messages')->where('reply_to', $message->id)->exists()) {
                return true;
            }

            $settings = $this->automation->settings();
            if (! $this->automation->allows($order, $settings, $channel->platform, $message->voice_reference !== null)) {
                return true;
            }
            $draft = $drafts->lockForUpdate()->first();
            if ($draft && $draft->updated_at->lt(now()->subDay())) {
                $draft->delete();
                $draft = null;
            }
            $feature = $draft?->feature ?? $intent;
            if (! in_array($feature, [self::ORDER, self::BOOKING], true)) {
                return false;
            }

            $blocked = $this->automation->blockedAction($order, $settings, $feature);
            if ($blocked) {
                $draft?->delete();
                $reply = $this->automation->fallbacks($order, $settings)[$blocked];
            } else {
                $language = match ($setup->business_data['reply_language'] ?? '') {
                    'Bangla' => 1, 'Banglish' => 2, default => 0,
                };
                if (! $draft) {
                    $draft = new AutomationIntake;
                    $draft->setup_id = $setup->id;
                    $draft->conversation_id = $message->conversation_id;
                    $draft->channel = $channel->platform;
                    $draft->feature = $feature;
                    $draft->details = [];
                    $draft->save();
                    $reply = self::QUESTIONS['name'][$language].' '.self::QUESTIONS['start'][$language];
                } else {
                    $reply = $this->advance($draft, trim($text), $language);
                }
            }

            DB::table('automation_messages')->where('id', $message->id)->update(['is_intake' => true]);
            DB::table('automation_messages')->insert([
                'conversation_id' => $message->conversation_id, 'reply_to' => $message->id,
                'direction' => 'outgoing', 'body' => $reply, 'status' => 'queued',
                'fallback_feature' => $blocked, 'is_intake' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('automation_conversations')->where('id', $message->conversation_id)->update(['updated_at' => now()]);

            return true;
        }, 3);
    }

    private function advance(AutomationIntake $draft, string $text, int $language): string
    {
        $say = fn (string $key) => self::QUESTIONS[$key][$language];
        if (in_array(mb_strtolower($text), ['cancel', '/cancel', 'stop', 'বাতিল', 'বাদ'], true)) {
            $draft->delete();

            return $say('cancel');
        }

        $details = $draft->details;
        $fields = self::FIELDS[$draft->feature];
        $field = $fields[count($details)] ?? null;
        $timezone = config('app.timezone');
        if ($field) {
            $answer = $this->answer($field, $text);
            if ($answer === null) {
                return $say('invalid').' '.$say($field).(in_array($field, ['date', 'time']) ? ' '.$timezone : '');
            }
            $details[$field] = $answer;
            $draft->details = $details;
            $draft->save();
            $next = $fields[count($details)] ?? null;
            if ($next) {
                return $say($next).(in_array($next, ['date', 'time']) ? ' '.$timezone : '');
            }
        }

        $slot = null;
        if ($draft->feature === self::BOOKING) {
            $slot = Carbon::parse($details['date'].' '.$details['time'], $timezone);
            if ($slot->lte(now()) || $slot->format('H:i') !== $details['time']
                || AutomationIntake::where('setup_id', $draft->setup_id)->where('appointment_at', $slot)->exists()) {
                unset($details['date'], $details['time']);
                $draft->details = $details;
                $draft->save();

                return $say('busy').' '.$say('date').' '.$timezone;
            }
        }
        if ($field === null && in_array(mb_strtolower($text), ['yes', 'confirm', 'হ্যাঁ', 'জি', 'ji'], true)) {
            $draft->appointment_at = $slot;
            $draft->confirmed_at = now();
            $draft->save();

            return $say($slot ? 'booking' : 'order').' #'.$draft->id.($slot ? ' · '.$slot->format('Y-m-d H:i').' '.$timezone : '');
        }

        return implode("\n", $details).($slot ? ' '.$timezone : '')."\n".$say('review');
    }

    private function answer(string $field, string $text): ?string
    {
        if (in_array($field, ['date', 'time', 'phone'], true)) {
            $text = strtr($text, array_combine(mb_str_split('০১২৩৪৫৬৭৮৯'), range(0, 9)));
        }
        if ($field === 'time') {
            foreach (['H:i', 'g:i A', 'g A'] as $format) {
                $time = \DateTimeImmutable::createFromFormat('!'.$format, strtoupper($text));
                if ($time && ! \DateTimeImmutable::getLastErrors()) {
                    return $time->format('H:i');
                }
            }

            return null;
        }
        $rules = match ($field) {
            'name' => ['max:100', 'regex:/\p{L}/u'],
            'email' => ['email:rfc', 'max:254'],
            'phone' => ['regex:/^\+?[0-9 ()-]{7,30}$/D', 'regex:/^(?:\D*\d){7,15}\D*$/D'],
            'date' => ['date_format:Y-m-d', 'after_or_equal:today'],
            'address' => ['min:3', 'max:500'],
            'product' => ['max:200'],
        };

        return Validator::make(['value' => $text], ['value' => ['required', 'string', ...$rules]])->passes() ? $text : null;
    }
}
