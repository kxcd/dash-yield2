<?php declare(strict_types=1);
// ================================== PARAMETERS ==================================
require "configs/.config-compute.php"; // for connection to Dash Core (RPC), CoinGecko (API key)
require "configs/config.php"; // for fiat currencies & languages list


// ================================== FUNCTIONS ==================================

// curl
function http_get_json(string $url): array {
	$ch = curl_init($url);
	curl_setopt_array($ch, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_USERAGENT      => "Mozilla/5.0",
		CURLOPT_TIMEOUT        => 12,
	]);
	$resp = curl_exec($ch);
	if ($resp === false) {
		throw new Exception("cURL error (http_get_json) : " . curl_error($ch));
	}
	$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	if ($httpCode !== 200) {
		throw new Exception("HTTP error (http_get_json) : " . $httpCode);
	}
	$json = json_decode($resp, true);
	if ($json === null) {
		throw new Exception("Invalid JSON response (http_get_json) : " . substr($resp, 0, 200));
	}
	return $json;
}

// Local Dash Core node request function
function dash_rpc(string $method, array $params = []):array|int|bool {
	global $urlDC, $userDC, $passwordDC;
	$payload = json_encode([
		'method' => $method,
		'params' => $params,
		'id'     => 1
	]);
	$ch = curl_init($urlDC);
	curl_setopt_array($ch, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
		CURLOPT_USERPWD        => "$userDC:$passwordDC",
		CURLOPT_POSTFIELDS     => $payload,
		CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
		CURLOPT_CONNECTTIMEOUT => 5,
		CURLOPT_TIMEOUT        => 15,
	]);
	$response = curl_exec($ch);
	if ($response === false) {
		throw new Exception('cURL error (dash_rpc) : ' . curl_error($ch));
	}
	$data = json_decode($response, true);
	if (isset($data['error']) && $data['error'] !== null) {
		throw new Exception('RPC Error: ' . json_encode($data['error']));
	}
	if (!isset($data['result'])) {
		throw new Exception('RPC: empty or invalid response, HTTP ' . curl_getinfo($ch, CURLINFO_HTTP_CODE));
	}
	return $data['result'];
}

// XKCD's (complex) functions
require("./XKCD-functions.php");



// ================================== JSONs GENERATION ==================================

$now = time();
$collateral = array("MN" => 1000, "Evo" => 4000);

$JSON["generated"]["timestamp"] = $now;
$JSON["generated"]["readable"] = date("Y-m-d H:i:s", $now);


// Possible update of lastPrices.json ================================
// (contains Dash/USD price and USD/fiats prices) ====================

$JSON["lastPrices"] = [];

if (!is_dir("cache") && !@mkdir("cache", 0775) && !is_dir("cache"))
	error_log("Dash Yield: cannot create cache/");

// Determine if an update is needed or if lastPrices.json is missing
$file_exists = file_exists("cache/lastPrices.json");
$needs_initial_fetch = !$file_exists;
if ($file_exists) {
	$rawContent = file_get_contents("cache/lastPrices.json");
		$data_temp = json_decode($rawContent, true);
		if ($data_temp !== null) {
			$JSON["lastPrices"] = $data_temp;
			$JSON["lastPrices"]["status"] = ["JSON read"]; // do not accumulate
		} else {
			$JSON["lastPrices"] = [];
			$JSON["lastPrices"]["status"][] = "JSON corrupted, trying to refresh";
		}
}

// Dash price update (CoinGecko) if missing or outdated
$needs_price_update = false;
if ($needs_initial_fetch ||
	empty($JSON["lastPrices"]["USD"]) ||
	(isset($JSON["lastPrices"]["USD"]["time"]["timestamp"]) &&
	($now - $JSON["lastPrices"]["USD"]["time"]["timestamp"]) > ($minutesCoinGecko * 60))) {
	$needs_price_update = true;
}
// After an attempt, successful or not, wait before calling CoinGecko again
if ($now - ($JSON["lastPrices"]["USD"]["last_attempt"] ?? 0) < $minutesCoinGecko * 60)
	$needs_price_update = false;
if ($needs_price_update) {
	$JSON["lastPrices"]["USD"]["last_attempt"] = $now;
	$JSON["lastPrices"]["USD"]["status"] = [];
	$JSON["lastPrices"]["USD"]["source"] = "CoinGecko";
	try {
		$data = http_get_json("https://api.coingecko.com/api/v3/coins/dash/market_chart?vs_currency=usd&days=365&x_cg_demo_api_key=" . $CoinGeckoAPIkey);
		if (isset($data["prices"]) && is_array($data["prices"])) {
			$prices = $data["prices"];
			$JSON["lastPrices"]["USD"]["time"] = ["timestamp" => $now, "readable" => date("Y-m-d H:i:s", $now)];
			$JSON["lastPrices"]["USD"]["365d"] = round($prices[0][1], 2);
			$JSON["lastPrices"]["USD"]["current"] = round($prices[count($prices) - 1][1], 2);
			$JSON["lastPrices"]["USD"]["status"][] = "Dash/USD price refreshed";
		}
	} catch (Exception $e) {
		$JSON["lastPrices"]["USD"]["status"][] = "Fetch failed: " . $e->getMessage();
	}
}

// Exchange rates update (Frankfurter.dev) if missing or outdated
$needs_exchange_update = false;
$rates = $JSON["lastPrices"]["conversion_rates"] ?? [];
$rates_age = $now - ($rates["time"]["timestamp"] ?? 0);
$since_attempt = $now - ($rates["last_attempt"] ?? 0);
// Refresh when outdated, but wait 5 minutes after an attempt before trying again
if ($rates_age > ($hoursExchangeRate * 60 * 60) && $since_attempt > 300) {
	$needs_exchange_update = true;
}
if ($needs_exchange_update) {
	$rates["source"] = "Frankfurter.dev";
	$rates["last_attempt"] = $now;
	$rates["status"] = [];
	$exch_rate_dates = array("now" => $now, "one-year-ago" => ($now - (365 * 24 * 60 * 60)));
	$succeeded = 0;
	foreach ($exch_rate_dates as $datename => $datestamp) {
		try {
			$data_exch_get = ($datename == "one-year-ago") ? "&date=" . date("Y-m-d", $datestamp) : "";
			$data_exch = http_get_json("https://api.frankfurter.dev/v2/rates?base=USD" . $data_exch_get);
			$fresh = ["time" => ["timestamp" => $datestamp, "readable" => date("Y-m-d H:i:s", $datestamp)], "USD" => 1];
			foreach ($data_exch as $row) { // Harvest exchange rates for followed fiat currencies
				if (isset($row["quote"], $row["rate"]) && isset($fiatcurrencies[$row["quote"]]))
					$fresh[$row["quote"]] = (float)$row["rate"];
			}
			if (count($fresh) <= 2) // only "time" and "USD": nothing usable
				throw new Exception("no rates in response");
			foreach (array_keys($fiatcurrencies) as $f) {
				if (!isset($fresh[$f]))
					$rates["status"][] = "Warning: missing rate for " . $f . " (" . $datename . ")";
			}
			$rates[$datename] = $fresh; // only replaced on success
			$succeeded++;
		} catch (Exception $e) {
			$rates["status"][] = "Exchange update failed (" . $datename . "): " . $e->getMessage();
		}
	}
	if ($succeeded === count($exch_rate_dates))
		$rates["time"] = ["timestamp" => $now, "readable" => date("Y-m-d H:i:s", $now)];
	$JSON["lastPrices"]["conversion_rates"] = $rates;
}

// Saving lastPrices.json 
if ($needs_price_update || $needs_exchange_update) {
	if (!file_put_contents("cache/lastPrices.json", json_encode($JSON["lastPrices"], JSON_PRETTY_PRINT), LOCK_EX))
		$JSON["lastPrices"]["status"][] = "failed to save JSON";
	else
		$JSON["lastPrices"]["status"][] = "JSON saved";
}


	
// Calculation of the two ROIs (APYs) using XKCD's function ==================================

try {
	$MNcount = dash_rpc("masternode count");
	$nbblocs = (int) dash_rpc('getblockcount');
} catch (Exception $e) {
	error_log("Dash Yield: " . $e->getMessage());
	http_response_code(503);
	echo json_encode(["error" => "Dash node unavailable"]);
	exit(1);
}
// The JSON structure in the line below is to prepare a possible APY history in the JSON results, somehow, I don't know when nor why - just to get ready
$JSON["APY"][$now] = getMnApy((int) $MNcount["detailed"]["evo"]["enabled"], (int) $MNcount["detailed"]["regular"]["enabled"], getMnReward($nbblocs));

// saved in the history of both ROIs (APYs), at most once a day ======
$historiqueAPY = [];
$handle = @fopen("cache/APYhistory.json", "c+"); // creates the file if missing
if (!$handle) {
	error_log("Dash Yield: history file access impossible");
} else {
	if (flock($handle, LOCK_EX)) {
		$contenu = stream_get_contents($handle);
		$decoded = ($contenu === "") ? [] : json_decode($contenu, true);
		if (!is_array($decoded)) {
			error_log("Dash Yield: history file corrupted, left untouched");
		} else {
			$historiqueAPY = $decoded;
			$last = $historiqueAPY ? max(array_column($historiqueAPY, 0)) : 0;
			if ($now - $last >= 24 * 60 * 60) {
				$historiqueAPY[] = [$now, $JSON["APY"][$now]["MN"], $JSON["APY"][$now]["Evo"]];
				$encoded = json_encode($historiqueAPY);
				rewind($handle);
				if (!ftruncate($handle, 0) || fwrite($handle, $encoded) !== strlen($encoded))
					error_log("Dash Yield: history recording impossible");
			}
		}
		flock($handle, LOCK_UN);
	}
	fclose($handle);
}


// Days of the past year actually covered by the history
$first = $historiqueAPY ? min(array_column($historiqueAPY, 0)) : $now;
$JSON["simulationpast365d"]["history_days"] = min(365, intdiv($now - $first, 24 * 60 * 60));

// Earnings calculation + simulation over 365 days using XKCD's function  ==================================

$dashPriceUSD = $JSON["lastPrices"]["USD"]["current"] ?? 0;

foreach ($collateral as $type => $amount) {
	// Calculation of annual & monthly income for a MN & an Evo
	$JSON["rewards"]["yearly"][$type]["DASH"] = round(($JSON["APY"][$now][$type] / 100) * $collateral[$type], 8);
	$JSON["rewards"]["monthly"][$type]["DASH"] = round($JSON["rewards"]["yearly"][$type]["DASH"] / 12, 8);
	foreach (array_keys($fiatcurrencies) as $fiatcurrency) {
		$currentfiat = strtoupper($fiatcurrency); 
		$rate = ($currentfiat == "USD") ? 1.0 : ($JSON["lastPrices"]["conversion_rates"]["now"][$currentfiat] ?? null);
		if ($rate === null)
			continue;
		$JSON["rewards"]["yearly"][$type][$currentfiat] = round($JSON["rewards"]["yearly"][$type]["DASH"] * $dashPriceUSD * $rate, 0);
		$JSON["rewards"]["monthly"][$type][$currentfiat] = round($JSON["rewards"]["yearly"][$type][$currentfiat] / 12, 0);
	}
	
	// Simulations over the previous 365 days
	$dashPrice365d = $JSON["lastPrices"]["USD"]["365d"] ?? 0;
	foreach (array_keys($fiatcurrencies) as $fiatcurrency) {
		$currentfiat = strtoupper($fiatcurrency); 
		$rate = ($currentfiat == "USD") ? 1.0 : ($JSON["lastPrices"]["conversion_rates"]["now"][$currentfiat] ?? null);
		$pastRate = ($currentfiat == "USD") ? 1.0 : ($JSON["lastPrices"]["conversion_rates"]["one-year-ago"][$currentfiat] ?? null);
		if ($rate === null || $pastRate === null)
			continue;

		$rewardspast365d = calculateInterestAndAPY($historiqueAPY, ($now - (365 * 24 * 60 * 60)), $now, $type, $collateral[$type]);
				
		$JSON["simulationpast365d"]["collateralpricepast365d"][$type][$currentfiat] = round($amount * $dashPrice365d * $pastRate, 0);
		$JSON["simulationpast365d"]["rewardspast365d"][$type]["APY365d"] = round($rewardspast365d["apy"], 1);
		$JSON["simulationpast365d"]["rewardspast365d"][$type]["DASH365d"] = round($rewardspast365d["interest"], 1);
		$JSON["simulationpast365d"]["rewardspast365d"][$type][$fiatcurrency] = round($rewardspast365d["interest"] * $dashPriceUSD * $rate, 0);
		
	}	
}




// ================================== HTML DISPLAY OR PURE JSON ==================================
if (isset($_GET["HTML"])) {
	echo "<pre>"; print_r($JSON); echo "</pre>";
} else {
	header("Content-Type: application/json");
	echo json_encode($JSON);
}

?>
