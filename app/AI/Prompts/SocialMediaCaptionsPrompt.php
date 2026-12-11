<?php

namespace App\AI\Prompts;

use App\AI\AIPrompt;
use App\Models\Mission;
use App\Models\MissionSession;
use App\Services\Souls\SoulTotals;

class SocialMediaCaptionsPrompt
{
    public static function for(Mission $mission): AIPrompt
    {
        return new AIPrompt(
            self::systemPrompt(),
            self::userPrompt(self::missionData($mission)),
            feature: 'social_media_captions',
        );
    }

    /**
     * @return array{school_name: string, mission_type: string, start_date: string, end_date: string, souls_count: int, sessions_count: int, sessions: list<string|null>}
     */
    private static function missionData(Mission $mission): array
    {
        return [
            'school_name' => (string) $mission->school?->name,
            'mission_type' => (string) $mission->missionType?->name,
            'start_date' => $mission->start_date->format('F j, Y'),
            'end_date' => $mission->end_date->format('F j, Y'),
            'souls_count' => SoulTotals::forMission($mission)->total,
            'sessions_count' => $mission->missionSessions->count(),
            'sessions' => array_values(
                $mission->missionSessions->map(fn(MissionSession $session) => $session->notes)->all(),
            ),
        ];
    }

    private static function systemPrompt(): string
    {
        return 'You are a Christian social media content creator specializing in mission outreach content. 
        Your task is to create engaging, authentic, and inspiring social media captions based on mission data from Parkroad Fellowship.
        
        IMPORTANT GUIDELINES:
        - Keep content appropriate for public sharing
        - Focus on positive impact and community transformation
        - Use inclusive, welcoming language
        - Include references to Jesus, Gospel, and Christ naturally
        - Make content engaging but authentic
        - Each platform has different audiences and tone requirements
        - Add our contact information for school bookings: 
          Phone/WhatsApp: +254 728 788 000
        
        REQUIRED HASHTAGS TO INCLUDE: #Jesus #Christ #Gospel
        
        RESPONSE FORMAT: Return ONLY a valid JSON object with this exact structure. Do NOT wrap the response in markdown code blocks or any other formatting:
        {
            "instagram": {
                "caption": "caption text here",
                "hashtags": "#Jesus #Christ #Gospel #additional #hashtags"
            },
            "facebook": {
                "message": "message text here"
            },
            "youtube": {
                "description": "description text here",
                "tags": "Jesus,Christ,Gospel,additional,tags"
            },
            "tiktok": {
                "caption": "caption text here",
                "hashtags": "#Jesus #Christ #Gospel #additional #hashtags"
            },
            "threads": {
                "text": "text here"
            }
        }';
    }

    /**
     * @param  array{school_name: string, mission_type: string, start_date: string, end_date: string, souls_count: int, sessions_count: int, sessions: list<string|null>}  $missionData
     */
    private static function userPrompt(array $missionData): string
    {
        $prompt = "Create social media captions for this mission outreach with a focus on looking back:\n\n";

        $prompt .= "MISSION DETAILS:\n";
        $prompt .= "School: {$missionData['school_name']}\n";
        $prompt .= "Mission Type: {$missionData['mission_type']}\n";

        if ($missionData['start_date']) {
            $prompt .= "Date: {$missionData['start_date']}";
            if ($missionData['end_date'] && $missionData['end_date'] !== $missionData['start_date']) {
                $prompt .= " - {$missionData['end_date']}";
            }
            $prompt .= "\n";
        }

        $prompt .= "\nSTUDENT COMMITMENTS ({$missionData['souls_count']} souls):\n";

        $prompt .= "\nSESSIONS CONDUCTED ({$missionData['sessions_count']} sessions):\n";
        if ($missionData['sessions_count'] > 0) {
            foreach ($missionData['sessions'] as $notes) {
                if ($notes) {
                    $prompt .= " - {$notes}";
                }
                $prompt .= "\n";
            }
        } else {
            $prompt .= "- General outreach activities\n";
        }

        $prompt .= "\nCreate engaging captions that celebrate God's work, the students who made commitments, and the sessions that took place. Make it inspiring and suitable for public sharing.";

        return $prompt;
    }
}
