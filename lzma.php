<?php

/*
 * LZMA1 encoder for PAY by square specifications 1.2.0, section 3.11 (LC=3, LP=0, PB=2, 128 KiB dictionary).
 * Produces a raw stream (no .lzma or .xz header) ending with an end marker, the same format as
 * `xz --format=raw --lzma1=lc=3,lp=0,pb=2,dict=128KiB`, so the system xz is not needed.
 *
 * Like xz, it chooses between literals, matches and repeated matches by their price in bits, computed from
 * the current probabilities (optimal parsing over a short window). On PAY by square data the output is
 * about as small as from xz.
 *
 * Needs 64-bit PHP: the range coder's low value has up to 33 bits.
 */

function lzma_compress($input)
{
	if (PHP_INT_SIZE < 8)
		throw new RuntimeException('LZMA encoder needs 64-bit PHP');
	$encoder = new LzmaEncoder($input);
	return $encoder->compress();
}

final class LzmaRangeEncoder
{
	private $bytes = '';
	private $low = 0; // up to 33 bits
	private $range = 0xFFFFFFFF;
	private $cache = 0;
	private $cacheSize = 1;

	public function bit(array &$probs, $index, $bit)
	{
		$prob = $probs[$index];
		$bound = ($this->range >> 11) * $prob;
		if ($bit === 0) {
			$this->range = $bound;
			$probs[$index] = $prob + ((2048 - $prob) >> 5);
		} else {
			$this->low += $bound;
			$this->range -= $bound;
			$probs[$index] = $prob - ($prob >> 5);
		}
		while ($this->range < 0x1000000) {
			$this->range <<= 8;
			$this->shiftLow();
		}
	}

	public function directBits($value, $count)
	{
		for ($i = $count - 1; $i >= 0; $i--) {
			$this->range >>= 1;
			if (($value >> $i) & 1)
				$this->low += $this->range;
			while ($this->range < 0x1000000) {
				$this->range <<= 8;
				$this->shiftLow();
			}
		}
	}

	public function tree(array &$probs, $offset, $numBits, $symbol)
	{
		$m = 1;
		for ($i = $numBits - 1; $i >= 0; $i--) {
			$bit = ($symbol >> $i) & 1;
			$this->bit($probs, $offset + $m, $bit);
			$m = ($m << 1) | $bit;
		}
	}

	public function reverseTree(array &$probs, $offset, $numBits, $symbol)
	{
		$m = 1;
		for ($i = 0; $i < $numBits; $i++) {
			$bit = ($symbol >> $i) & 1;
			$this->bit($probs, $offset + $m, $bit);
			$m = ($m << 1) | $bit;
		}
	}

	public function finish()
	{
		for ($i = 0; $i < 5; $i++)
			$this->shiftLow();
		return $this->bytes;
	}

	private function shiftLow()
	{
		$carry = $this->low >= 0x100000000 ? 1 : 0;
		if ($carry || $this->low < 0xFF000000) {
			$byte = $this->cache;
			do {
				$this->bytes .= chr(($byte + $carry) & 0xFF);
				$byte = 0xFF;
			} while (--$this->cacheSize !== 0);
			$this->cache = ($this->low >> 24) & 0xFF;
		}
		$this->cacheSize++;
		$this->low = ($this->low & 0xFFFFFF) << 8;
	}
}

// Prices of what the range encoder would write, in 1/16 bits as in xz. They only guide the choices,
// a wrong price makes the output larger but never invalid.
final class LzmaPrice
{
	private static $table;

	public static function init()
	{
		if (self::$table !== null)
			return;
		// -log2 of the probability of the encoded bit, looked up by the top 7 of its 11 bits
		self::$table = array();
		for ($i = 0; $i < 128; $i++)
			self::$table[$i] = (int) round(-log(($i * 16 + 8) / 2048, 2) * 16);
	}

	public static function bit($prob, $bit)
	{
		return self::$table[($bit ? 2048 - $prob : $prob) >> 4];
	}

	public static function tree(array $probs, $offset, $numBits, $symbol)
	{
		$price = 0;
		$m = 1;
		for ($i = $numBits - 1; $i >= 0; $i--) {
			$bit = ($symbol >> $i) & 1;
			$price += self::bit($probs[$offset + $m], $bit);
			$m = ($m << 1) | $bit;
		}
		return $price;
	}

	public static function reverseTree(array $probs, $offset, $numBits, $symbol)
	{
		$price = 0;
		$m = 1;
		for ($i = 0; $i < $numBits; $i++) {
			$bit = ($symbol >> $i) & 1;
			$price += self::bit($probs[$offset + $m], $bit);
			$m = ($m << 1) | $bit;
		}
		return $price;
	}
}

final class LzmaLengthEncoder
{
	private $choice;
	private $low;
	private $mid;
	private $high;

	public function __construct()
	{
		$this->choice = array_fill(0, 2, 1024);
		$this->low = array_fill(0, 8 << LzmaEncoder::PB, 1024);
		$this->mid = array_fill(0, 8 << LzmaEncoder::PB, 1024);
		$this->high = array_fill(0, 256, 1024);
	}

	public function encode(LzmaRangeEncoder $rc, $length, $posState)
	{
		$symbol = $length - LzmaEncoder::MATCH_LEN_MIN;
		if ($symbol < 8) {
			$rc->bit($this->choice, 0, 0);
			$rc->tree($this->low, $posState << 3, 3, $symbol);
		} else if ($symbol < 16) {
			$rc->bit($this->choice, 0, 1);
			$rc->bit($this->choice, 1, 0);
			$rc->tree($this->mid, $posState << 3, 3, $symbol - 8);
		} else {
			$rc->bit($this->choice, 0, 1);
			$rc->bit($this->choice, 1, 1);
			$rc->tree($this->high, 0, 8, $symbol - 16);
		}
	}

	public function price($length, $posState)
	{
		$symbol = $length - LzmaEncoder::MATCH_LEN_MIN;
		if ($symbol < 8)
			return LzmaPrice::bit($this->choice[0], 0) + LzmaPrice::tree($this->low, $posState << 3, 3, $symbol);
		if ($symbol < 16)
			return LzmaPrice::bit($this->choice[0], 1) + LzmaPrice::bit($this->choice[1], 0)
				+ LzmaPrice::tree($this->mid, $posState << 3, 3, $symbol - 8);
		return LzmaPrice::bit($this->choice[0], 1) + LzmaPrice::bit($this->choice[1], 1)
			+ LzmaPrice::tree($this->high, 0, 8, $symbol - 16);
	}
}

final class LzmaEncoder
{
	const LC = 3;
	const PB = 2;
	const POS_MASK = 3; // (1 << PB) - 1
	const DICT_SIZE = 131072; // 1 << 17

	const NUM_STATES = 12;
	const NUM_REPS = 4;
	const MATCH_LEN_MIN = 2;
	const MATCH_LEN_MAX = 273;
	const END_POS_MODEL_INDEX = 14;
	const NUM_FULL_DISTANCES = 128; // 1 << (END_POS_MODEL_INDEX >> 1)
	const NUM_ALIGN_BITS = 4;
	const NUM_LEN_TO_POS_STATES = 4;
	const NUM_POS_SLOT_BITS = 6;

	const MAX_CHAIN = 256; // hash chain candidates looked at per position
	const OPTIMUM_WINDOW = 256; // positions looked at by one optimal parsing step
	const NICE_LENGTH = 64; // a match this long is taken without looking further, and longer lengths are not tried

	// steps of the cheapest path
	const LITERAL = 0;
	const MATCH = 1;
	const REP = 2;
	const SHORT_REP = 3;

	private $data; // input bytes as integers
	private $size;
	private $rc;

	private $isMatch;
	private $isRep;
	private $isRepG0;
	private $isRepG1;
	private $isRepG2;
	private $isRep0Long;
	private $posSlots;
	private $specPos;
	private $align;
	private $literals;
	private $matchLengths;
	private $repLengths;

	// hash chains of positions with the same two leading bytes, newest first
	private $head = array();
	private $chain = array();
	private $inserted = 0;

	private $state = 0;
	private $reps = array(0, 0, 0, 0); // the last four match distances, all 0 at the start as in the decoder
	private $pos = 0;

	public function __construct($input)
	{
		LzmaPrice::init();
		$this->data = $input === '' ? array() : array_values(unpack('C*', $input));
		$this->size = count($this->data);
		$this->rc = new LzmaRangeEncoder();
		$this->isMatch = array_fill(0, self::NUM_STATES << self::PB, 1024);
		$this->isRep = array_fill(0, self::NUM_STATES, 1024);
		$this->isRepG0 = array_fill(0, self::NUM_STATES, 1024);
		$this->isRepG1 = array_fill(0, self::NUM_STATES, 1024);
		$this->isRepG2 = array_fill(0, self::NUM_STATES, 1024);
		$this->isRep0Long = array_fill(0, self::NUM_STATES << self::PB, 1024);
		$this->posSlots = array_fill(0, self::NUM_LEN_TO_POS_STATES << self::NUM_POS_SLOT_BITS, 1024);
		$this->specPos = array_fill(0, self::NUM_FULL_DISTANCES - self::END_POS_MODEL_INDEX, 1024);
		$this->align = array_fill(0, 1 << self::NUM_ALIGN_BITS, 1024);
		$this->literals = array_fill(0, 0x300 << self::LC, 1024);
		$this->matchLengths = new LzmaLengthEncoder();
		$this->repLengths = new LzmaLengthEncoder();
	}

	public function compress()
	{
		while ($this->pos < $this->size)
			$this->encodeCheapestPath();

		// end marker: a match with the largest distance
		$this->encodeMatch(self::MATCH_LEN_MIN, 0xFFFFFFFF, $this->pos & self::POS_MASK);
		return $this->rc->finish();
	}

	// Optimal parsing as in xz: node j is position pos + j, reached by the cheapest path found so far,
	// with the state and rep distances at the end of that path. Every step from a node (a literal, a short rep,
	// a rep match or a match of any length) is priced with the current probabilities. The window ends where
	// no step reaches further, after OPTIMUM_WINDOW positions or at a match of NICE_LENGTH. Then the cheapest
	// path to its end is encoded, which updates the probabilities for the next window.
	private function encodeCheapestPath()
	{
		$start = $this->pos;
		// price, state, reps, previous node, step, length, distance (match) or rep index (rep match)
		$nodes = array(array(0, $this->state, $this->reps, -1, self::LITERAL, 0, 0));
		$reach = 1;
		for ($j = 0; $j < $reach && $j < self::OPTIMUM_WINDOW; $j++) {
			list($price, $state, $reps) = $nodes[$j];
			$p = $start + $j;
			$posState = $p & self::POS_MASK;
			$maxLength = min(self::MATCH_LEN_MAX, $this->size - $p);
			$this->insertUpTo($p);

			$this->relax($nodes, $j, 1, $price + $this->literalPrice($p, $state, $reps[0], $posState),
				self::LITERAL, 0, $state < 4 ? 0 : ($state < 10 ? $state - 3 : $state - 6), $reps);

			if ($reps[0] < $p && $this->data[$p] === $this->data[$p - $reps[0] - 1])
				$this->relax($nodes, $j, 1, $price + $this->shortRepPrice($state, $posState),
					self::SHORT_REP, 0, $state < 7 ? 9 : 11, $reps);

			$longest = 0;
			for ($i = 0; $i < self::NUM_REPS; $i++) {
				if ($reps[$i] >= $p)
					continue; // the distance points before the start of the data
				$length = $this->matchLength($p, $reps[$i], $maxLength);
				if ($length < self::MATCH_LEN_MIN)
					continue;
				$longest = max($longest, $length);
				$repPrice = $price + $this->repPrice($i, $state, $posState);
				$newReps = $reps; // the used distance moves to the front
				for ($k = $i; $k > 0; $k--)
					$newReps[$k] = $reps[$k - 1];
				$newReps[0] = $reps[$i];
				foreach (self::lengthsToTry(self::MATCH_LEN_MIN, $length) as $len)
					$this->relax($nodes, $j, $len, $repPrice + $this->repLengths->price($len, $posState),
						self::REP, $i, $state < 7 ? 8 : 11, $newReps);
			}

			$matchPrice = $price + LzmaPrice::bit($this->isMatch[($state << self::PB) + $posState], 1)
				+ LzmaPrice::bit($this->isRep[$state], 0);
			$shorter = self::MATCH_LEN_MIN - 1;
			foreach ($this->matches($p, $maxLength) as $match) {
				list($length, $distance) = $match;
				$longest = max($longest, $length);
				$newReps = array($distance, $reps[0], $reps[1], $reps[2]);
				// lengths up to the previous match are cheaper with its closer distance
				foreach (self::lengthsToTry($shorter + 1, $length) as $len)
					$this->relax($nodes, $j, $len, $matchPrice + $this->matchLengths->price($len, $posState)
						+ $this->distancePrice($distance, $len), self::MATCH, $distance, $state < 7 ? 7 : 10, $newReps);
				$shorter = $length;
			}

			if ($longest >= self::NICE_LENGTH) {
				$reach = $j + $longest;
				break;
			}
			$reach = max($reach, $j + max(1, $longest));
		}

		$path = array();
		for ($k = $reach; $k > 0; $k = $nodes[$k][3])
			$path[] = $nodes[$k];
		for ($i = count($path) - 1; $i >= 0; $i--) {
			list(, , , , $step, $length, $arg) = $path[$i];
			$posState = $this->pos & self::POS_MASK;
			if ($step === self::LITERAL)
				$this->encodeLiteral($posState);
			else if ($step === self::SHORT_REP)
				$this->encodeShortRep($posState);
			else if ($step === self::REP)
				$this->encodeRep($arg, $length, $posState);
			else
				$this->encodeMatch($length, $arg, $posState);
			$this->pos += $length;
		}
	}

	private function relax(array &$nodes, $from, $length, $price, $step, $arg, $state, array $reps)
	{
		$to = $from + $length;
		if (!isset($nodes[$to]) || $price < $nodes[$to][0])
			$nodes[$to] = array($price, $state, $reps, $from, $step, $length, $arg);
	}

	// all lengths up to NICE_LENGTH, longer matches only with their full length
	private static function lengthsToTry($min, $max)
	{
		$lengths = $min <= min($max, self::NICE_LENGTH) ? range($min, min($max, self::NICE_LENGTH)) : array();
		if ($max > self::NICE_LENGTH)
			$lengths[] = $max;
		return $lengths;
	}

	private function insertUpTo($end)
	{
		for (; $this->inserted < $end; $this->inserted++) {
			if ($this->inserted + 1 >= $this->size)
				continue;
			$hash = $this->data[$this->inserted] | ($this->data[$this->inserted + 1] << 8);
			$this->chain[$this->inserted] = isset($this->head[$hash]) ? $this->head[$hash] : -1;
			$this->head[$hash] = $this->inserted;
		}
	}

	// distance is zero based (0 means the previous byte), as everywhere in LZMA
	private function matchLength($p, $distance, $maxLength)
	{
		$start = $p - $distance - 1;
		$length = 0;
		while ($length < $maxLength && $this->data[$start + $length] === $this->data[$p + $length])
			$length++;
		return $length;
	}

	// matches at $p from the hash chain as (length, distance), each longer and farther than the previous one
	private function matches($p, $maxLength)
	{
		$matches = array();
		if ($maxLength < self::MATCH_LEN_MIN)
			return $matches;
		$best = self::MATCH_LEN_MIN - 1;
		$hash = $this->data[$p] | ($this->data[$p + 1] << 8);
		$candidate = isset($this->head[$hash]) ? $this->head[$hash] : -1;
		for ($tries = 0; $candidate >= 0 && $tries < self::MAX_CHAIN; $tries++) {
			$distance = $p - $candidate - 1;
			if ($distance >= self::DICT_SIZE)
				break;
			$length = $this->matchLength($p, $distance, $maxLength);
			if ($length > $best) {
				$best = $length;
				$matches[] = array($length, $distance);
				if ($length === $maxLength)
					break;
			}
			$candidate = $this->chain[$candidate];
		}
		return $matches;
	}

	private static function posSlot($distance)
	{
		if ($distance < 4)
			return $distance;
		$highestBit = 0;
		for ($rest = $distance; $rest > 1; $rest >>= 1)
			$highestBit++;
		return ($highestBit << 1) | (($distance >> ($highestBit - 1)) & 1);
	}

	private function literalPrice($p, $state, $rep0, $posState)
	{
		$price = LzmaPrice::bit($this->isMatch[($state << self::PB) + $posState], 0);
		$byte = $this->data[$p];
		$offset = 0x300 * ($p > 0 ? $this->data[$p - 1] >> (8 - self::LC) : 0);
		if ($state < 7)
			return $price + LzmaPrice::tree($this->literals, $offset, 8, $byte);
		$matchByte = $this->data[$p - $rep0 - 1];
		$context = 1;
		$same = true;
		for ($i = 7; $i >= 0; $i--) {
			$bit = ($byte >> $i) & 1;
			$index = $context;
			if ($same) {
				$matchBit = ($matchByte >> $i) & 1;
				$index += (1 + $matchBit) << 8;
				$same = $matchBit === $bit;
			}
			$price += LzmaPrice::bit($this->literals[$offset + $index], $bit);
			$context = ($context << 1) | $bit;
		}
		return $price;
	}

	private function distancePrice($distance, $length)
	{
		$slot = self::posSlot($distance);
		$lenToPosState = min($length - self::MATCH_LEN_MIN, self::NUM_LEN_TO_POS_STATES - 1);
		$price = LzmaPrice::tree($this->posSlots, $lenToPosState << self::NUM_POS_SLOT_BITS, self::NUM_POS_SLOT_BITS, $slot);
		if ($slot >= 4) {
			$footerBits = ($slot >> 1) - 1;
			$base = (2 | ($slot & 1)) << $footerBits;
			$reduced = $distance - $base;
			if ($slot < self::END_POS_MODEL_INDEX)
				$price += LzmaPrice::reverseTree($this->specPos, $base - $slot - 1, $footerBits, $reduced);
			else
				$price += ($footerBits - self::NUM_ALIGN_BITS) * 16 // direct bits cost 1 bit each
					+ LzmaPrice::reverseTree($this->align, 0, self::NUM_ALIGN_BITS, $reduced & ((1 << self::NUM_ALIGN_BITS) - 1));
		}
		return $price;
	}

	// a rep match without its length
	private function repPrice($index, $state, $posState)
	{
		$price = LzmaPrice::bit($this->isMatch[($state << self::PB) + $posState], 1) + LzmaPrice::bit($this->isRep[$state], 1);
		if ($index === 0)
			return $price + LzmaPrice::bit($this->isRepG0[$state], 0)
				+ LzmaPrice::bit($this->isRep0Long[($state << self::PB) + $posState], 1);
		$price += LzmaPrice::bit($this->isRepG0[$state], 1);
		if ($index === 1)
			return $price + LzmaPrice::bit($this->isRepG1[$state], 0);
		return $price + LzmaPrice::bit($this->isRepG1[$state], 1) + LzmaPrice::bit($this->isRepG2[$state], $index - 2);
	}

	private function shortRepPrice($state, $posState)
	{
		return LzmaPrice::bit($this->isMatch[($state << self::PB) + $posState], 1) + LzmaPrice::bit($this->isRep[$state], 1)
			+ LzmaPrice::bit($this->isRepG0[$state], 0) + LzmaPrice::bit($this->isRep0Long[($state << self::PB) + $posState], 0);
	}

	private function encodeMatch($length, $distance, $posState)
	{
		$this->rc->bit($this->isMatch, ($this->state << self::PB) + $posState, 1);
		$this->rc->bit($this->isRep, $this->state, 0);
		$this->matchLengths->encode($this->rc, $length, $posState);
		$slot = self::posSlot($distance);
		$lenToPosState = min($length - self::MATCH_LEN_MIN, self::NUM_LEN_TO_POS_STATES - 1);
		$this->rc->tree($this->posSlots, $lenToPosState << self::NUM_POS_SLOT_BITS, self::NUM_POS_SLOT_BITS, $slot);
		if ($slot >= 4) {
			$footerBits = ($slot >> 1) - 1;
			$base = (2 | ($slot & 1)) << $footerBits;
			$reduced = $distance - $base;
			if ($slot < self::END_POS_MODEL_INDEX) {
				$this->rc->reverseTree($this->specPos, $base - $slot - 1, $footerBits, $reduced);
			} else {
				$this->rc->directBits($reduced >> self::NUM_ALIGN_BITS, $footerBits - self::NUM_ALIGN_BITS);
				$this->rc->reverseTree($this->align, 0, self::NUM_ALIGN_BITS, $reduced & ((1 << self::NUM_ALIGN_BITS) - 1));
			}
		}
		$this->reps = array($distance, $this->reps[0], $this->reps[1], $this->reps[2]);
		$this->state = $this->state < 7 ? 7 : 10;
	}

	// a match with one of the last four distances, which moves to the front
	private function encodeRep($index, $length, $posState)
	{
		$this->rc->bit($this->isMatch, ($this->state << self::PB) + $posState, 1);
		$this->rc->bit($this->isRep, $this->state, 1);
		if ($index === 0) {
			$this->rc->bit($this->isRepG0, $this->state, 0);
			$this->rc->bit($this->isRep0Long, ($this->state << self::PB) + $posState, 1);
		} else {
			$this->rc->bit($this->isRepG0, $this->state, 1);
			if ($index === 1) {
				$this->rc->bit($this->isRepG1, $this->state, 0);
			} else {
				$this->rc->bit($this->isRepG1, $this->state, 1);
				$this->rc->bit($this->isRepG2, $this->state, $index - 2);
			}
			$distance = $this->reps[$index];
			for ($k = $index; $k > 0; $k--)
				$this->reps[$k] = $this->reps[$k - 1];
			$this->reps[0] = $distance;
		}
		$this->repLengths->encode($this->rc, $length, $posState);
		$this->state = $this->state < 7 ? 8 : 11;
	}

	// one byte repeated from rep0
	private function encodeShortRep($posState)
	{
		$this->rc->bit($this->isMatch, ($this->state << self::PB) + $posState, 1);
		$this->rc->bit($this->isRep, $this->state, 1);
		$this->rc->bit($this->isRepG0, $this->state, 0);
		$this->rc->bit($this->isRep0Long, ($this->state << self::PB) + $posState, 0);
		$this->state = $this->state < 7 ? 9 : 11;
	}

	private function encodeLiteral($posState)
	{
		$this->rc->bit($this->isMatch, ($this->state << self::PB) + $posState, 0);
		$byte = $this->data[$this->pos];
		$offset = 0x300 * ($this->pos > 0 ? $this->data[$this->pos - 1] >> (8 - self::LC) : 0);
		if ($this->state < 7) {
			$this->rc->tree($this->literals, $offset, 8, $byte);
		} else {
			// after a match the decoder uses the byte at rep0 as extra context
			$matchByte = $this->data[$this->pos - $this->reps[0] - 1];
			$context = 1;
			$same = true;
			for ($i = 7; $i >= 0; $i--) {
				$bit = ($byte >> $i) & 1;
				$index = $context;
				if ($same) {
					$matchBit = ($matchByte >> $i) & 1;
					$index += (1 + $matchBit) << 8;
					$same = $matchBit === $bit;
				}
				$this->rc->bit($this->literals, $offset + $index, $bit);
				$context = ($context << 1) | $bit;
			}
		}
		$this->state = $this->state < 4 ? 0 : ($this->state < 10 ? $this->state - 3 : $this->state - 6);
	}
}
