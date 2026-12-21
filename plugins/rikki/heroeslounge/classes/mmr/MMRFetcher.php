<?php namespace Rikki\Heroeslounge\classes\MMR;

use Rikki\Heroeslounge\classes\MMR\AuthCode;
use Rikki\Heroeslounge\Models\GameParticipation;
use Rikki\Heroeslounge\Models\Season;
use Rikki\Heroeslounge\Models\Sloth as SlothModel;
use Log;

class MMRFetcher
{
    const DEFAULT_MMR = 3100;
    const MINIMUM_MATCHES_PER_GAMEMODE = 150;

    public static function getMMR($mmrData)
    {
        if (array_key_exists("Storm League", $mmrData) && $mmrData["Storm League"]["games_played"] >= self::MINIMUM_MATCHES_PER_GAMEMODE) {
            return $mmrData["Storm League"]["mmr"];
        }

        if (array_key_exists("Quick Match", $mmrData) && $mmrData["Quick Match"]["games_played"] >= self::MINIMUM_MATCHES_PER_GAMEMODE) {
            return $mmrData["Quick Match"]["mmr"];
        }

        return self::DEFAULT_MMR;
    }

    public static function fetchMMR()
    {
        $sloths = SlothModel::where('mmr', 0)->get();

        foreach ($sloths as $sloth) {
            set_time_limit(30);
            self::updateMMR($sloth);
        }
        Log::info("Finished fetching MMRs");
    }

    public static function updateMMRs()
    {
        $sloths = self::getRecentlyActiveSloths();
        foreach ($sloths as $sloth) {
            set_time_limit(30);
            self::updateMMR($sloth);
        }
        Log::info("Finished updating MMRs");
    }

    public static function updateMMR($sloth)
    {
        $battletag = $sloth->battle_tag;
        $region = $sloth->getHeroesProfileRegionId();

        $url = 'https://www.heroesprofile.com/api/external/v1/players/mmr?mode=json&battletag=' . urlencode($battletag) . '&region=' . $region;

        $ch = curl_init($url);
        $requestHeaders = [
                'Authorization: Bearer ' . AuthCode::getHeroesProfileKey(),
                'Accept: application/json',
        ];

        $responseHeaders = [];

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $requestHeaders);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($curl, $header) use (&$responseHeaders) {
            $len = strlen($header);
            $header = explode(':', $header, 2);
            if (count($header) < 2) {
                return $len;
            }

            $responseHeaders[strtolower(trim($header[0]))][] = trim($header[1]);
            return $len;
        });

        $output = curl_exec($ch);

        curl_close($ch);

        SlothModel::where('id', $sloth->id)->update(['heroesprofile_mmr' => self::DEFAULT_MMR]);
        if ($output != "null") {
            $data = json_decode($output, true);
            if (isset($data['ratings'])) {
                $mmr = self::getMMR($data['ratings']);
                SlothModel::where('id', $sloth->id)->update(['heroesprofile_mmr' => $mmr]);
            }
        }

        // Check if we've hit the rate-limit and retry the request.
        if (array_key_exists('retry-after', $responseHeaders)) {
            $throttleTime = $responseHeaders['retry-after'][0];
            if ($throttleTime > 0) {
                set_time_limit($throttleTime + 30);
                sleep($throttleTime);
                self::updateMMR($sloth);
            }
        }
    }

    public static function getRecentlyActiveSloths() {
        // We want the 1000 most recently created sloths, plus the ones participating in current seasons, and anyone recently participating in a match.
        $slothsMatches = [];
        $lastGP = GameParticipation::orderBy('id', 'desc')->first();
        $interestingGPs = GameParticipation::where('id', '>', $lastGP->id - 10000)->get();
        foreach ($interestingGPs as $gp) {
            $slothsMatches[] = $gp->sloth_id;
        }

        $lastSloth = SlothModel::orderBy('id', 'desc')->first();
        for ($i = $lastSloth->id - 1000; $i <= $lastSloth->id; $i++) {
            $slothsMatches[] = $i;
        }

        $seasons = Season::where('is_active', '1')->get();

        foreach ($seasons as $lastSeason) {
            foreach ($lastSeason->free_agents as $sloth) {
                $slothsMatches[] = $sloth->id;
            }
            foreach ($lastSeason->teams as $team) {
                foreach ($team->sloths as $sloth) {
                    $slothsMatches[] = $sloth->id;
                }
            }
            foreach ($lastSeason->divisions as $div) {
                foreach ($div->teams as $team) {
                    foreach ($team->sloths as $sloth) {
                        $slothsMatches[] = $sloth->id;
                    }
                }
            }
        }

        $uniqueSloths = array_unique($slothsMatches);
        $recentlyActiveSloths = SlothModel::whereIn('id', $slothsMatches)->get();
        return $recentlyActiveSloths;
    }
}
