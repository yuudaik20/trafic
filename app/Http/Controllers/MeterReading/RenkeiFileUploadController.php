<?php

namespace App\Http\Controllers\MeterReading;

use App\Http\Controllers\Common\FileUploadBaseController;
use App\Http\Requests\meterReading\RenkeiFileUploadRequest;
use App\Logic\ConsumerLogic;
use App\Logic\FinalTightLogic;
use App\Logic\McsRenkeiLayoutLogic;
use App\Logic\MeterReadingLogic;
use App\Logic\MeterReadingSummaryLogic;
use App\Logic\MitsuurokoRenkeiLayoutLogic;
use App\Logic\NoneHeaderRenkeiLayoutLogic;
use App\Logic\RenkeiFileImportRowLogic;
use App\Logic\RenkeiFileUploadLogic;
use App\Logic\SearchMeterReadingLogic;
use App\Models\MeterReadingUploadHistory;
use App\Models\MeterReadingUploadRequest;
use Auth;
use Carbon\Carbon;
use Illuminate\Http\Request;

class RenkeiFileUploadController extends FileUploadBaseController
{
    /**
     * showIndex
     *
     * @param  Request  $request
     * @return view
     */
    public function showIndex()
    {
        // 表示許可会社一覧取得
        $userAllowCompany = \RoleHelper::getUserAllowCompany();

        return \View::make('meterReading.renkeiFileUpload')
            ->with('userAllowCompany', $userAllowCompany);
    }

    /**
     * 帳票のインポート
     */
    public function exeUpload(RenkeiFileUploadRequest $request)
    {
        \DB::beginTransaction();

        $meterReadingUploadRequest = $this->setInitialMeterReadingUploadRequest($request);
        $tmpMessages = [];
        // 本締めチェック
        $isExistsFinalTight = FinalTightLogic::getFinalTightInfoAtCompany([
            'searchCompanyId' => $request->input('registDivisionCode'),
            'searchMeterReadingAtY' => $request->input('searchMeterReadingY'),
            'searchMeterReadingAtM' => $request->input('searchMeterReadingM'),
            'searchMeterReadingCategory' => $request->input('searchTightDiv'),
        ], true)->exists();
        if ($isExistsFinalTight) {
            \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_ERR2'));
            $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_ERR2');
            $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

            return \Redirect::back()->withInput();
        }

        // レイアウト取得
        $layout = RenkeiFileUploadLogic::getUploadLayout($request->input('registDivisionCode'));
        $layoutDetails = RenkeiFileUploadLogic::getUploadLayoutDetail($request->input('registDivisionCode'));
        if (is_null($layout) || is_null($layoutDetails)) {
            \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR2'));
            $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR2');
            $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

            return \Redirect::back()->withInput();
        }

        // アップロードファイル内容を取得
        $file = $request->file('uploadFile');
        $fileName = $file->getClientOriginalName();

        // 行データ取得
        $fileRows = RenkeiFileUploadLogic::fileToRows($layout, $file);
        RenkeiFileUploadLogic::convertToUtf8($fileRows);

        // 各レイアウトから値の取得
        $originalRows = collect([]);
        if ($layout->isMcsLayout()) {
            // MCS標準フォーマットの場合
            $nowCompanyId = '';
            $lastLayoutLogic = null;
            // 1行毎に変換していく
            foreach ($fileRows as $index => $fileRow) {
                $layoutLogic = new McsRenkeiLayoutLogic($layout, $layoutDetails, $fileRow);
                if ($layoutLogic->isSkipDivision()) {
                    // スキップ行ならスキップ
                    continue;
                } elseif ($layoutLogic->isHeader()) {
                    if (isset($lastLayoutLogic) && ($lastLayoutLogic->isHeader() || $lastLayoutLogic->isData())) {
                        // ヘッダー行だが前の行がヘッダーかデータの場合はエラー
                        \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR'));
                        $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR');
                        $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                        return \Redirect::back()->withInput();
                    }
                    $nowCompanyId = $layoutLogic->getCompanyId();
                } elseif ($layoutLogic->isData()) {
                    if (is_null($lastLayoutLogic) || $lastLayoutLogic->isFooter()) {
                        // データ行だが前の行が無いかフッターの場合はエラー
                        \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR'));
                        $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR');
                        $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                        return \Redirect::back()->withInput();
                    }
                    // 行を保持
                    $cols = $layoutLogic->toArray($index + 1, $nowCompanyId);
                    $originalRows->push($cols);
                } elseif ($layoutLogic->isFooter()) {
                    if (is_null($lastLayoutLogic) || ! $lastLayoutLogic->isData()) {
                        // フッター行だが前の行が無いかデータ行以外の場合はエラー
                        \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR'));
                        $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR');
                        $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                        return \Redirect::back()->withInput();
                    }
                } else {
                    // 区分が不正
                    \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR'));
                    $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR');
                    $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                    return \Redirect::back()->withInput();
                }
                $lastLayoutLogic = $layoutLogic;
            }

            if (isset($lastLayoutLogic) && $lastLayoutLogic->isHeader()) {
                // 最後がヘッダーならエラー
                \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR'));
                $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR');
                $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                return \Redirect::back()->withInput();
            }
        } elseif ($layout->isMitsuurokoLayout()) {
            // ミツウロコ新レイアウト
            $lastLayoutLogic = null;
            // 1行毎に変換していく
            foreach ($fileRows as $index => $fileRow) {
                $layoutLogic = new MitsuurokoRenkeiLayoutLogic($layout, $layoutDetails, $fileRow);
                if ($layoutLogic->isHeader()) {
                    if (isset($lastLayoutLogic) && ($lastLayoutLogic->isHeader() || $lastLayoutLogic->isData())) {
                        // ヘッダー行だが前の行がヘッダーかデータの場合はエラー
                        \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR'));
                        $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR');
                        $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                        return \Redirect::back()->withInput();
                    }
                } elseif ($layoutLogic->isData()) {
                    if (is_null($lastLayoutLogic) || $lastLayoutLogic->isFooter()) {
                        // データ行だが前の行が無いかフッターの場合はエラー
                        \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR'));
                        $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR');
                        $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                        return \Redirect::back()->withInput();
                    }
                    // 行を保持
                    $cols = $layoutLogic->toArray($index + 1, $request->input('registDivisionCode'));
                    $originalRows->push($cols);
                } elseif ($layoutLogic->isFooter()) {
                    if (is_null($lastLayoutLogic) || ! $lastLayoutLogic->isData()) {
                        // フッター行だが前の行が無いかデータ行以外の場合はエラー
                        \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR'));
                        $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR');
                        $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                        return \Redirect::back()->withInput();
                    }
                } else {
                    // 区分が不正
                    \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR'));
                    $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR');
                    $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                    return \Redirect::back()->withInput();
                }
                $lastLayoutLogic = $layoutLogic;
            }

            if (isset($lastLayoutLogic) && $lastLayoutLogic->isHeader()) {
                // 最後がヘッダーならエラー
                \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR'));
                $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR');
                $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                return \Redirect::back()->withInput();
            }
        } else {
            // ヘッダー無しレイアウト
            foreach ($fileRows as $index => $fileRow) {
                $layoutLogic = new NoneHeaderRenkeiLayoutLogic($layout, $layoutDetails, $fileRow);
                if ($layoutLogic->isSkip()) {
                    // スキップ行ならスキップ
                    continue;
                }
                $cols = $layoutLogic->toArray($index + 1, $request->input('registDivisionCode'));
                $originalRows->push($cols);
            }
        }

        // バリデーション
        foreach ($originalRows as $row) {
            foreach ($layoutDetails as $layoutDetail) {
                // カラムを1つずつチェックしていく
                $validator = parent::validator($row[$layoutDetail->field_name], $layoutDetail->field_type, $layoutDetail->field_name, $row['row_no']);
                if (! is_null($validator)) {
                    // バリデーションエラーが発生した時点で処理を中止してエラーメッセージを表示
                    \Flash::error($validator);

                    return \Redirect::back()->withInput();
                }
            }
            // 消費者の特定で必要なカラムが無い場合は例外とする
            // (データ不良。meter_reading_upload_layout_detailsのfield_nameに存在しない)
            if (
                ($layout->isConsumerIdentifyByConsumerId() && ! array_key_exists('consumer_id', $row))
                || ($layout->isConsumerIdentifyByConsumerCode() && ! array_key_exists('consumer_code', $row))
                || ($layout->isConsumerIdentifyByAnotherSystemCode() && ! array_key_exists('another_system_code', $row))
            ) {
                // ここに入る場合、消費者の特定に必要な項目がmeter_reading_upload_layout_detailsで定義されていない
                \Log::error(
                    sprintf(
                        'Inconsistency identify key. company_id[%s] meter_reading_upload_layouts.id[%d] meter_reading_upload_layouts.consumer_identify_category[%s]',
                        $request->input('registDivisionCode'),
                        $layout->id,
                        $layout->consumer_identify_category
                    )
                );
                \Flash::error(\MsgHelper::get('MSG_UPLOAD_ERR'));
                $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_ERR');
                $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                return \Redirect::back()->withInput();
            }
        }

        // データが0件だった場合はフォーマットエラーで処理を中止する
        if ($originalRows->count() === 0) {
            \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR'));
            $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR');
            $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

            return \Redirect::back()->withInput();
        }
        // 会社毎にデータが0件ならエラー(MCSレイアウトでヘッダー(会社1)→データ→フッター→ヘッダー(会社2)で切れた場合が該当)
        foreach ($originalRows->groupBy('company_id') as $companyRows) {
            if ($companyRows->count() === 0) {
                \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR'));
                $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_FORMAT_ERR');
                $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                return \Redirect::back()->withInput();
            }
        }

        // 検針日の未来日付チェック判定フラグ
        $ymdFutureCheckFlg = false;
        $errorLine = null;

        // 実行中のユーザーの表示許可会社情報を取得
        $userAllowCompanies = \RoleHelper::getUserAllowCompany();

        // 変換処理
        $rows = $originalRows->map(function ($originalRow) use ($layout, $request, $userAllowCompanies, &$ymdFutureCheckFlg, &$errorLine) {
            $row = RenkeiFileUploadLogic::convertFromRenkeiFile($layout, $request->input('registDivisionCode'), $originalRow);
            if ($layout->isConsumerIdentifyByConsumerId()) {
                $keyType = RenkeiFileImportRowLogic::KEY_TYPE_CONSUMER_ID;
            } elseif ($layout->isConsumerIdentifyByConsumerCode()) {
                $keyType = RenkeiFileImportRowLogic::KEY_TYPE_CONSUMER_CODE;
            } elseif ($layout->isConsumerIdentifyByAnotherSystemCode()) {
                $keyType = RenkeiFileImportRowLogic::KEY_TYPE_ANOTHER_SYSTEM_CODE;
            }

            // 検針日の未来日付チェック
            $today = now()->format('Ymd');
            if ($row->readingAt > $today && $errorLine === null) {
                $ymdFutureCheckFlg = true;
                // 最初にエラーが発生した行番号を取得
                $errorLine = $row->rowNo ?? null;

            }

            // 消費者情報取得
            $row->setConsumer($keyType, $userAllowCompanies, $request->input('searchMeterReadingYM'));
            // ガスメーター桁数により指針値の設定を行う
            $row->gasMeterDigit = isset($row->consumer) ? $row->consumer->gas_meter_digit : 4;
            RenkeiFileUploadLogic::convertApplyPointer($row, $row->gasMeterDigit);

            if (isset($row->consumer)) {
                $row->setLastMeterReading($request->input('searchMeterReadingYM'));
            }
            // レイアウトに使用量の項目が設定されていなければ差分から取得(差分が計算できない場合は0.0で初期化)
            if (! array_key_exists('used_amount', $originalRow)) {
                $row->setUsedAmount();
            }

            // 未検針区分判定
            $row->judgeNotReadCategory();

            return $row;
        });

        // 検針日に未来日付が入力されていればエラー
        if ($ymdFutureCheckFlg) {
            // 行番号付きのエラーメッセージを表示
            $errorMessage = str_replace('行目', "{$errorLine}行目", \MsgHelper::get('MSG_METER_READING_FUTURE_DATE_ERR'));
            \Flash::error($errorMessage);
            $tmpMessages[] = $errorMessage;
            $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

            return \Redirect::back()->withInput();
        }

        // MCSレイアウト(複数会社が入る)の場合、画面入力された会社IDが変換後の会社IDに含まれていなければエラー
        if ($layout->isMcsLayout()) {
            if (! RenkeiFileUploadLogic::isFileSplitCompany($request->input('registDivisionCode'))) {
                // アップロードファイル内に画面に入力された会社IDが含まれていなければエラー(ファイルが分割されている会社はチェック対象外)
                $companyRow = $rows->first(function ($row) use ($request) {
                    return $row->companyId == $request->input('registDivisionCode');
                });
                if (is_null($companyRow)) {
                    \Flash::error(\MsgHelper::get('MSG_UPLOAD_FILE_ERR'));
                    $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_FILE_ERR');
                    $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

                    return \Redirect::back()->withInput();
                }
            }
        }

        // 重複判定
        $rows->each(function ($row, $key) use ($rows) {
            $consumerId = $row->getConsumerId();
            if (is_null($consumerId)) {
                return;
            }
            // 同じ消費者IDの情報を検索
            $firstDuplicateRowKey = $rows->search(function ($row) use ($consumerId) {
                return $row->getConsumerId() === $consumerId;
            });
            if ($firstDuplicateRowKey === false) {
                // 存在しない場合は何もしない
                return;
            }

            // 重複行のデータを取得
            $firstDuplicateRow = $rows->get($firstDuplicateRowKey);

            if ($row->notReadCategory === (int) \ConstantHelper::get('notReadCategoryTypeCheckList', '1.未検針')
                || $row->notReadCategory === (int) \ConstantHelper::get('notReadCategoryTypeCheckList', '2.未提出')) {
                // 未検針区分が「1.未検針」または「2.未提出」の場合、「3.検針」のデータがあれば自身を削除する
                if ($firstDuplicateRow->notReadCategory === (int) \ConstantHelper::get('notReadCategoryTypeCheckList', '3.検針')) {
                    $rows->forget($key);
                }
            } elseif ($row->notReadCategory === (int) \ConstantHelper::get('notReadCategoryTypeCheckList', '3.検針')) {
                // 検針の場合、同じ消費者の情報が検針以外なら検針以外のレコードを削除
                if ($firstDuplicateRow->notReadCategory !== (int) \ConstantHelper::get('notReadCategoryTypeCheckList', '3.検針')) {
                    $rows->forget($firstDuplicateRowKey);
                }
            }
        });
        // ソート
        if ($layout->isConsumerIdentifyByConsumerId()) {
            RenkeiFileImportRowLogic::sortByConsumerId($rows);
        } elseif ($layout->isConsumerIdentifyByConsumerCode()) {
            RenkeiFileImportRowLogic::sortByConsumerCode($rows);
        } elseif ($layout->isConsumerIdentifyByAnotherSystemCode()) {
            RenkeiFileImportRowLogic::sortByAnotherSystemCode($rows);
        }

        $meterReadingAtMin = null;
        $meterReadingAtMax = null;

        $allUploadCount = 0;
        $allSkipCount = 0;
        $allErrorCount = 0;
        $rowsByCompany = $rows->groupBy(function ($row) {
            return $row->companyId;
        });

        $decreasedMeterDigitConsumerIds = [];

        try {
            foreach ($rowsByCompany as $companyId => $companyRows) {
                $errorCount = 0;
                // アップロード情報作成
                $meterReadingUploadHistory = new MeterReadingUploadHistory;
                $meterReadingUploadHistory->company_id = $companyId;
                $meterReadingUploadHistory->meter_reading_ym = $request->input('searchMeterReadingYM');
                $meterReadingUploadHistory->meter_reading_category = $request->input('searchTightDiv');
                $meterReadingUploadHistory->upload_file_name = $fileName;
                $meterReadingUploadHistory->upload_data_count = 0;
                $meterReadingUploadHistory->reading_skip_count = 0;

                // 更新者情報登録
                \CommonHelper::updateInfoRegist($meterReadingUploadHistory, 'create');
                if (! $meterReadingUploadHistory->save()) {
                    throw new \Exception('meter_reading_upload_histories create error');
                }

                $registerRows = collect([]);
                $registConsumerIds = [];

                foreach ($companyRows as $row) {
                    $isSkip = $row->isSkip(
                        $request->input('searchMeterReadingY'),
                        $request->input('searchMeterReadingM'),
                        $request->input('searchTightDiv'),
                        $layout,
                        false
                    );
                    $gasMeterDigit = isset($row->consumer) ? $row->consumer->gas_meter_digit : 4;
                    $isError = $row->judgeError($request->input('searchMeterReadingYM'), $request->input('searchTightDiv'), $gasMeterDigit);

                    // メーター交換していれば登録
                    if (! $row->isDeletedConsumerError() && $row->isMeterExchange()) {
                        $args = [
                            'searchMeterReadingY' => $request->input('searchMeterReadingY'),
                            'searchMeterReadingM' => $request->input('searchMeterReadingM'),
                            'registMeterExchangeAt' => $row->getMeterExchangeAt()->format('Ymd'),
                            'registConsumerId' => $row->getConsumerId(),
                            'registOldMeterPoint' => $row->oldMeterPoint,
                            'registNewMeterPoint' => $row->newMeterPoint,
                            'uploadHistoryId' => $meterReadingUploadHistory->id,
                            'registDivisionCode' => $row->companyId,
                            'registhMeterReadingCategory' => $request->input('searchTightDiv'),
                            'searchConsumerCode' => $row->consumerCode,
                            'searchAnotherSystemCode' => $row->anotherSystemCode,
                        ];
                        $result = ConsumerLogic::registMeterExchange($args);
                        $msg = null;
                        if ($result === false) {
                            \Log::error(__CLASS__.'::'.__FUNCTION__.' [L]:'.__LINE__, ['FileUploadController::registMeterExchange Fail', $result, $args]);
                            throw new \Exception('meter_exchange_histories create error.');
                        } elseif ($result === 'meterExchInfoWoAnyTypeOfMR') {
                            // 検針情報が存在しないのにメーター交換情報が渡されたとき
                            $msg = '消費者ID '.$args['registConsumerId'].' '.\MsgHelper::get('MSG_INPUT_METER_EXCHANGE_WO_ANY_TYPE_OF_MR_INFO_ERR');
                        } elseif ($result === 'meterExchInfoUnexpectedMeterExchAt') {
                            // 初回検針日 > メーター交換日のとき
                            $msg = '消費者ID '.$args['registConsumerId'].' '.\MsgHelper::get('MSG_INPUT_METER_EXCHGE_UNEXPECTED_METER_EXCH_AT_ERR');
                        } elseif ($result === 'meterExchInfoFutureMeterExchAt') {
                            // 現在時刻 < メーター交換日のとき
                            $msg = '消費者ID '.$args['registConsumerId'].' '.\MsgHelper::get('MSG_INPUT_METER_EXCHGE_FUTURE_METER_EXCH_AT_ERR');
                        } elseif (is_string($result)) {
                            throw new \Exception('illegal result. result:'.$result);
                        }
                        if (isset($msg)) {
                            \DB::rollback();
                            \Flash::error($msg);
                            $tmpMessages[] = $msg;

                            \DB::beginTransaction();
                            $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);
                            \DB::commit();

                            return \Redirect::back()->withInput();
                        }
                    }

                    // 消費者情報更新
                    if ($layout->isMcsLayout() && ! $row->isUpdateConsumerSkipCompany()) {
                        // MCSレイアウトかつ消費者情報の更新をスキップする会社ではない場合、消費者情報の更新
                        if (! $row->isDeletedConsumerError() && isset($row->consumer) && isset($row->consumerNameKanji) && isset($row->consumerNameKana)) {

                            // 更新前後の値を保持
                            $row->meterDigitBefore = $row->consumer->gas_meter_digit ?? null;
                            $row->meterReadingStopCategoryBefore = $row->consumer->meter_reading_stop_category ?? null;
                            $row->meterDigitAfter = $row->newGasMeterDigit ?? $row->consumer->gas_meter_digit ?? null;
                            $row->meterReadingStopCategoryAfter = $row->useDivide ?? $row->consumer->meter_reading_stop_category ?? null;

                            if (! $row->updateConsumer()) {
                                throw new \Exception('consumer update fail. consumer_id: '.$row->getConsumerId());
                            }
                            // 消費者情報再取得
                            if ($layout->isConsumerIdentifyByConsumerId()) {
                                $keyType = RenkeiFileImportRowLogic::KEY_TYPE_CONSUMER_ID;
                            } elseif ($layout->isConsumerIdentifyByConsumerCode()) {
                                $keyType = RenkeiFileImportRowLogic::KEY_TYPE_CONSUMER_CODE;
                            } elseif ($layout->isConsumerIdentifyByAnotherSystemCode()) {
                                $keyType = RenkeiFileImportRowLogic::KEY_TYPE_ANOTHER_SYSTEM_CODE;
                            }
                            $row->setConsumer($keyType, $userAllowCompanies, $request->input('searchMeterReadingYM'));

                            $row->notReadCategory = $row->meterReadingStopCategoryAfter;
                        }
                    }

                    // 桁数の差分確認
                    if (
                        isset($row->meterDigitBefore, $row->meterDigitAfter) &&
                        $row->meterDigitBefore > $row->meterDigitAfter // 減少判定
                    ) {
                        $decreasedMeterDigitConsumerIds[] = $row->getConsumerId();
                    }

                    if ($isSkip) {
                        // スキップは何もしない
                        $meterReadingUploadHistory->reading_skip_count++;
                    } elseif ($isError && $row->isSkipError()) {
                        // エラーはあるがスキップエラーの場合は何もしない
                        $meterReadingUploadHistory->reading_skip_count++;
                    } elseif (! $isError) {
                        // エラーが無ければ登録
                        $registerRows->push($row);
                        // 自動開栓登録
                        if ($row->isNotMeterReadingCategoryMeterReading()) {
                            $result = $row->createAutomaticOpening($request->input('searchMeterReadingY'), $request->input('searchMeterReadingM'));
                            if ($result === false) {
                                throw new \Exception('automatic_opening create error');
                            }
                        }
                        // 登録する行の消費者の消費者IDを配列に格納
                        if (isset($row->consumer) && ! in_array($row->consumer->consumer_id, $registConsumerIds)) {
                            array_push($registConsumerIds, $row->consumer->consumer_id);
                        }
                    } else {
                        // エラー
                        $errorCount++;
                        $result = $row->createMeterReadingUploadError($meterReadingUploadHistory->id, $request->input('searchTightDiv'), $request->input('searchMeterReadingYM'), $request->input('registDivisionCode'));
                        if ($result === false) {
                            throw new \Exception('meter_reading_upload_errors create error');
                        }
                        // 自動開栓登録
                        if ($row->isNotMeterReadingCategoryMeterReading()) {
                            $result = $row->createAutomaticOpening($request->input('searchMeterReadingY'), $request->input('searchMeterReadingM'));
                            if ($result === false) {
                                throw new \Exception('automatic_opening create error');
                            }
                        }
                    }
                }

                // 同一年月でstatus_categoryが2、3の検針情報が登録されている検針情報がある場合は対象の検針情報を論理削除する
                if (! \CommonHelper::isArrayEmpty($registConsumerIds)) {
                    MeterReadingLogic::deleteMeterReadingByUploadFile(
                        $request->input('registDivisionCode'),
                        $registConsumerIds,
                        $request->input('searchMeterReadingY'),
                        $request->input('searchMeterReadingM'),
                        $request->input('searchTightDiv')
                    );
                }

                // 登録対象の行データを検針情報に変換
                $meterReadings = $registerRows->map(function ($row) use ($meterReadingUploadHistory, $request) {
                    return $row->convertToMeterReading(
                        $meterReadingUploadHistory->id,
                        $request->input('searchMeterReadingYM'),
                        $request->input('searchTightDiv')
                    );
                });

                // 必要に応じて検針情報更新履歴に登録する
                foreach ($meterReadings as $meterReading) {
                    if (! MeterReadingLogic::registMeterReadingUpdateHistoryInfoByFileUpload($meterReading)) {
                        throw new \Exception('meter_reading_update_histories create error');
                    }
                }

                // マージ
                $mergedMeterReadings = MeterReadingLogic::merge($meterReadings, $layout, false);

                // 検針情報バルクインサート
                $chunkedMeterReadings = $mergedMeterReadings->chunk(MeterReadingLogic::BULK_INSERT_MAX_RECORDS_REDING);
                foreach ($chunkedMeterReadings as $meterReadings) {
                    $bulkMeterReadings = $meterReadings->map(function ($meterReading) {
                        $meterReading->created_at = \CommonHelper::getNow();
                        $meterReading->updated_at = \CommonHelper::getNow();

                        return $meterReading->getBulkArray();
                    });
                    \CommonHelper::insertOrUpdate($bulkMeterReadings->all(), 'meter_readings');
                }

                // バルクインサート後はmeter_readings.idがインスタンスに反映されないため、再検索し検索検針を保存
                $meterReadingUploadHistory->meterReadings()->get()->each(function ($meterReading) {
                    SearchMeterReadingLogic::saveSearchMeterReading($meterReading);
                });

                // 登録した検針があればサマリー更新
                if ($registerRows->count() > 0) {
                    if (! MeterReadingSummaryLogic::updateMeterReadingSummary($request->input('searchMeterReadingY').$request->input('searchMeterReadingM'), $request->input('searchTightDiv'), $companyId)) {
                        throw new \Exception('meter_reading_summary update error');
                    }
                }

                // 取り込んだ検針情報の検針日の最小、最大を取得
                if (! $mergedMeterReadings->isEmpty()) {
                    // 処理対象の会社の検針日の最小、最大を取得
                    $meterReadingAtMinByCompany = $mergedMeterReadings->min('meter_reading_at');
                    $meterReadingAtMaxByCompany = $mergedMeterReadings->max('meter_reading_at');
                    if (is_null($meterReadingAtMin) && is_null($meterReadingAtMax)) {
                        $meterReadingAtMin = $meterReadingAtMinByCompany;
                        $meterReadingAtMax = $meterReadingAtMaxByCompany;
                    } else {
                        if (isset($meterReadingAtMinByCompany)) {
                            $meterReadingAtMin = $meterReadingAtMin > $meterReadingAtMinByCompany ? $meterReadingAtMinByCompany : $meterReadingAtMin;
                        }
                        if (isset($meterReadingAtMaxByCompany)) {
                            $meterReadingAtMax = $meterReadingAtMax < $meterReadingAtMaxByCompany ? $meterReadingAtMaxByCompany : $meterReadingAtMax;
                        }
                    }
                }

                // 件数更新
                $allErrorCount += $errorCount;
                $allSkipCount += $meterReadingUploadHistory->reading_skip_count;
                $allUploadCount += $errorCount + $registerRows->count();
                $meterReadingUploadHistory->upload_data_count = $errorCount + $registerRows->count();
                if (! $meterReadingUploadHistory->save()) {
                    throw new \Exception('meter_reading_upload_histories create error');
                }
            }

            // アップロードファイルをS3もしくはローカルに格納
            RenkeiFileUploadLogic::stockUploadFile($file, $fileName);

            $meterReadingUploadRequest->upload_data_count = $allUploadCount;
            $meterReadingUploadRequest->create_data_count = $allUploadCount;
            $meterReadingUploadRequest->error_data_count = $allErrorCount;
            $meterReadingUploadRequest->reading_skip_count = $allSkipCount;

            if ($allErrorCount > 0) {
                \Flash::warning($allErrorCount.\MsgHelper::get('MSG_METER_READING_ERR_REGIST_SUCCESS'));
                $tmpMessages[] = $allErrorCount.\MsgHelper::get('MSG_METER_READING_ERR_REGIST_SUCCESS');
            }
            if ($allSkipCount > 0) {
                \Flash::warning($allSkipCount.\MsgHelper::get('MSG_METER_READING_SKIP_REGIST_SUCCESS'));
                $tmpMessages[] = $allSkipCount.\MsgHelper::get('MSG_METER_READING_SKIP_REGIST_SUCCESS');
            }
        } catch (\Throwable $e) {
            \DB::rollback();
            \Log::error(__CLASS__.'::'.__FUNCTION__.' [L]:'.__LINE__, [$e->getMessage()]);
            \Flash::error(\MsgHelper::get('MSG_UPLOAD_ERR'));
            $tmpMessages[] = \MsgHelper::get('MSG_UPLOAD_ERR');

            // 検針アップロードリクエスト情報は保存する
            \DB::beginTransaction();
            $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);
            \DB::commit();

            return \Redirect::back()->withInput();
        }

        // 取り込んだ検針の検針日の範囲をフラッシュメッセージで表示する
        if (! is_null($meterReadingAtMin) && ! is_null($meterReadingAtMax)) {
            // 成功メッセージの取得
            $uploadSuccessMessage = \MsgHelper::get('MSG_UPLOAD_SUCCESS');
            \Flash::success($uploadSuccessMessage);
            $tmpMessages[] = $uploadSuccessMessage;

            // 検針日の範囲メッセージの取得
            $meterReadingRangeMessage = $meterReadingAtMin->format('Y/m/d').'~'.$meterReadingAtMax->format('Y/m/d').\MsgHelper::get('MSG_UPLOAD_METER_READING_RANGE');
            \Flash::success($meterReadingRangeMessage);
            $tmpMessages[] = $meterReadingRangeMessage;
        } else {
            // 日付情報がなかった場合のフラッシュメッセージ
            $noDateMessage = \MsgHelper::get('MSG_UPLOAD_SUCCESS_NO_DATE');
            \Flash::info($noDateMessage);
            $tmpMessages[] = $noDateMessage;
        }

        // 桁数変更があった場合のメッセージ表示
        if (! empty($decreasedMeterDigitConsumerIds)) {
            $consumerIdList = implode(',', $decreasedMeterDigitConsumerIds);
            $meterDigitChangeMessage = \MsgHelper::get('MSG_METER_DIGIT_CHANGED').$consumerIdList;
            \Flash::info($meterDigitChangeMessage);
            $tmpMessages[] = $meterDigitChangeMessage;
        }

        // アップロードリクエスト情報を保存
        $this->saveMeterReadingUploadRequest($meterReadingUploadRequest, $tmpMessages);

        // 二重送信対策
        \Session::regenerateToken();

        return \Redirect::to('meterReading/renkeiFileUpload')->withInput($request->except(['_token']));
    }

    private function setInitialMeterReadingUploadRequest(Request $request): MeterReadingUploadRequest
    {
        $model = new MeterReadingUploadRequest;
        $model->company_id = $request->input('registDivisionCode');
        $model->meter_reading_ym = $request->input('searchMeterReadingY').$request->input('searchMeterReadingM');
        $model->meter_reading_category = $request->input('searchTightDiv');
        $model->upload_data_count = 0;
        $model->reading_skip_count = 0;
        $model->create_data_count = 0;
        $model->update_data_count = 0;
        $model->error_data_count = 0;
        $model->message = [];
        $model->upload_type = 1; // TODO 後で置き換え
        // $model->is_output = 0;
        $model->updated_user_id = Auth::user()->id;
        $model->updated_category = 1;
        $model->request_start_time = Carbon::now();

        $file = $request->file('uploadFile');
        $model->upload_file_name = $file->getClientOriginalName();

        return $model;
    }

    private function saveMeterReadingUploadRequest(MeterReadingUploadRequest $model, array $messages): void
    {
        // 以下の項目については途中で設定済みの前提
        // $model->upload_data_count
        // $model->reading_skip_count
        // $model->create_data_count
        // $model->update_data_count
        // $model->error_data_count

        $model->request_end_time = Carbon::now();
        $model->request_execution_time = (int) $model->request_start_time->diffInSeconds($model->request_end_time, true);
        $model->message = implode('：：', $messages);
        $model->save();
        \DB::commit();
    }
}
