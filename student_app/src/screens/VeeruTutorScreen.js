import React, { useState, useEffect, useRef, useCallback } from 'react';
import {
    View,
    Text,
    StyleSheet,
    TouchableOpacity,
    ActivityIndicator,
    ScrollView,
    TextInput,
    Alert,
    Animated,
    Platform,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { LinearGradient } from 'expo-linear-gradient';
import { Ionicons } from '@expo/vector-icons';
import { Audio } from 'expo-av';
import * as FileSystem from 'expo-file-system/legacy';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useTheme } from '../context/ThemeContext';
import { useLanguage } from '../context/LanguageContext';
import { BASE_URL } from '../api/config';
import {
    fetchTutorSession,
    prefetchTopicAudio,
    sendTutorInteraction,
    saveTutorProgress,
} from '../api/tutor';

const LANG_OPTIONS = [
    { code: 'mr', label: 'मराठी' },
    { code: 'hi', label: 'हिंदी' },
    { code: 'en', label: 'English' },
];

const AUTO_LISTEN_SECONDS = 9;

const VeeruTutorScreen = ({ navigation, route, user }) => {
    const { theme, isDarkMode } = useTheme();
    const { language: appLang } = useLanguage();
    const { chapter, initialMode = 'FULL', user: paramUser } = route.params || {};
    const [activeUser, setActiveUser] = useState(user || paramUser || null);

    useEffect(() => {
        if (!activeUser) {
            AsyncStorage.getItem('user_data')
                .then((raw) => raw || AsyncStorage.getItem('user'))
                .then((raw) => {
                    if (raw) setActiveUser(JSON.parse(raw));
                })
                .catch(() => {});
        }
    }, [activeUser]);

    const [tutorLang, setTutorLang] = useState('mr'); // Default Marathi as requested
    const [mode, setMode] = useState(initialMode); // 'FULL' | 'SHORT_RECALL'

    const [loading, setLoading] = useState(true);
    const [errorMsg, setErrorMsg] = useState(null);
    const [topics, setTopics] = useState([]);
    const [currentIdx, setCurrentIdx] = useState(0);
    const [praiseAudioPath, setPraiseAudioPath] = useState(null);
    const [remainingTurns, setRemainingTurns] = useState(20);

    // State machine: 'idle' | 'playing' | 'paused' | 'recording_doubt' | 'recording_answer' | 'thinking' | 'playing_reply'
    const [tutorState, setTutorState] = useState('idle');
    const [liveTranscript, setLiveTranscript] = useState('');
    const [liveReply, setLiveReply] = useState('');
    const [textFallback, setTextFallback] = useState('');
    const [showTextInput, setShowTextInput] = useState(false);
    const [listenCountdown, setListenCountdown] = useState(0);

    const soundRef = useRef(null);
    const recordingRef = useRef(null);
    const autoListenTimerRef = useRef(null);
    const pausedPositionRef = useRef(0);
    const pulseAnim = useRef(new Animated.Value(1)).current;

    const currentTopic = topics[currentIdx] || null;

    // Pulse animation while speaking or recording
    useEffect(() => {
        if (tutorState === 'playing' || tutorState === 'playing_reply' || tutorState.startsWith('recording')) {
            const loop = Animated.loop(
                Animated.sequence([
                    Animated.timing(pulseAnim, { toValue: 1.12, duration: 550, useNativeDriver: true }),
                    Animated.timing(pulseAnim, { toValue: 1, duration: 550, useNativeDriver: true }),
                ])
            );
            loop.start();
            return () => loop.stop();
        } else {
            pulseAnim.setValue(1);
        }
    }, [tutorState, pulseAnim]);

    const cleanupAudio = useCallback(async () => {
        if (autoListenTimerRef.current) {
            clearInterval(autoListenTimerRef.current);
            autoListenTimerRef.current = null;
        }
        try {
            if (soundRef.current) {
                await soundRef.current.stopAsync();
                await soundRef.current.unloadAsync();
                soundRef.current = null;
            }
        } catch (e) {}
        try {
            if (recordingRef.current) {
                await recordingRef.current.stopAndUnloadAsync();
                recordingRef.current = null;
            }
        } catch (e) {}
    }, []);

    useEffect(() => {
        return () => {
            cleanupAudio();
        };
    }, [cleanupAudio]);

    const loadSession = useCallback(async () => {
        if (!chapter?.chapter_id) return;
        await cleanupAudio();
        setLoading(true);
        setErrorMsg(null);
        setLiveReply('');
        setLiveTranscript('');
        setTutorState('idle');

        try {
            await Audio.setAudioModeAsync({
                allowsRecordingIOS: false,
                playsInSilentModeIOS: true,
                shouldDuckAndroid: true,
            });

            const res = await fetchTutorSession(
                chapter.chapter_id,
                activeUser?.user_id || 0,
                tutorLang,
                mode
            );

            if (res?.status !== 'success' || !res?.data?.topics?.length) {
                throw new Error(res?.message || 'Could not load AI Tutor lesson.');
            }

            const loadedTopics = res.data.topics;
            setTopics(loadedTopics);
            setPraiseAudioPath(res.data.praise_audio_path || null);
            setRemainingTurns(res.data.progress?.remaining_turns ?? 20);

            // Resume from last_topic_index if in FULL mode
            let startPos = 0;
            if (mode === 'FULL' && res.data.progress?.last_topic_index > 0) {
                const foundIdx = loadedTopics.findIndex(
                    (t) => t.topic_index === res.data.progress.last_topic_index
                );
                if (foundIdx >= 0) startPos = foundIdx;
            }
            setCurrentIdx(startPos);
            setLoading(false);

            // Auto-play starting topic and prefetch next
            if (loadedTopics[startPos]?.audio_path) {
                playTopicAudio(loadedTopics, startPos);
            }
            if (loadedTopics[startPos + 1] && !loadedTopics[startPos + 1].audio_path) {
                prefetchTopicAudio(loadedTopics[startPos + 1].id).then((pf) => {
                    if (pf?.status === 'success' && pf.data?.audio_path) {
                        setTopics((prev) =>
                            prev.map((item) =>
                                item.id === loadedTopics[startPos + 1].id
                                    ? { ...item, audio_path: pf.data.audio_path }
                                    : item
                            )
                        );
                    }
                });
            }
        } catch (err) {
            setLoading(false);
            setErrorMsg(err?.message || 'Failed to load Veeru Tutor.');
        }
    }, [chapter?.chapter_id, activeUser?.user_id, tutorLang, mode, cleanupAudio]);

    useEffect(() => {
        loadSession();
    }, [loadSession]);

    const playTopicAudio = async (topicList, index, resumeFromMs = 0) => {
        const target = topicList[index];
        if (!target) return;

        await cleanupAudio();
        setLiveReply('');

        let audioPath = target.audio_path;
        if (!audioPath) {
            setTutorState('thinking');
            const gen = await prefetchTopicAudio(target.id);
            if (gen?.status === 'success' && gen.data?.audio_path) {
                audioPath = gen.data.audio_path;
                setTopics((prev) =>
                    prev.map((item) =>
                        item.id === target.id ? { ...item, audio_path: audioPath } : item
                    )
                );
            } else {
                setTutorState('idle');
                return;
            }
        }

        // Prefetch next topic in background
        const nextTopic = topicList[index + 1];
        if (nextTopic && !nextTopic.audio_path) {
            prefetchTopicAudio(nextTopic.id).then((pf) => {
                if (pf?.status === 'success' && pf.data?.audio_path) {
                    setTopics((prev) =>
                        prev.map((item) =>
                            item.id === nextTopic.id ? { ...item, audio_path: pf.data.audio_path } : item
                        )
                    );
                }
            });
        }

        try {
            await Audio.setAudioModeAsync({
                allowsRecordingIOS: false,
                playsInSilentModeIOS: true,
            });
            const fullUrl = audioPath.startsWith('http') ? audioPath : `${BASE_URL}/${audioPath}`;
            const { sound } = await Audio.Sound.createAsync(
                { uri: fullUrl },
                { shouldPlay: true, positionMillis: resumeFromMs }
            );
            soundRef.current = sound;
            setTutorState('playing');

            sound.setOnPlaybackStatusUpdate((status) => {
                if (status.isLoaded && status.didJustFinish) {
                    handleTopicAudioFinished(topicList, index);
                }
            });
        } catch (e) {
            setTutorState('idle');
        }
    };

    const handleTopicAudioFinished = (topicList, index) => {
        const finishedTopic = topicList[index];
        if (activeUser?.user_id && chapter?.chapter_id && mode === 'FULL') {
            saveTutorProgress({
                userId: activeUser.user_id,
                chapterId: chapter.chapter_id,
                language: tutorLang,
                lastTopicIndex: finishedTopic.topic_index,
                totalTopics: topicList.length,
                completed: index === topicList.length - 1,
            });
        }

        // STATE 3: If this topic ends with a recall question, auto-open Mic for student's answer!
        if (finishedTopic?.recall_question && finishedTopic.recall_question.trim() !== '') {
            startRecording('recording_answer', true);
        } else {
            setTutorState('idle');
        }
    };

    const pauseTeachingForInterrupt = async () => {
        try {
            if (soundRef.current) {
                const status = await soundRef.current.getStatusAsync();
                if (status.isLoaded) {
                    pausedPositionRef.current = status.positionMillis || 0;
                    await soundRef.current.pauseAsync();
                }
            }
        } catch (e) {}
    };

    const startRecording = async (targetState = 'recording_doubt', autoStop = false) => {
        if (remainingTurns <= 0) {
            Alert.alert('Daily Limit Reached', 'You have used your 20 live voice doubts for today. You can still listen to all chapter topics!');
            return;
        }

        await pauseTeachingForInterrupt();

        try {
            const perm = await Audio.requestPermissionsAsync();
            if (!perm.granted) {
                Alert.alert('Microphone Permission', 'Please allow microphone access to talk with Veeru.');
                setTutorState('paused');
                return;
            }

            await Audio.setAudioModeAsync({
                allowsRecordingIOS: true,
                playsInSilentModeIOS: true,
            });

            const { recording } = await Audio.Recording.createAsync(
                Audio.RecordingOptionsPresets.HIGH_QUALITY
            );
            recordingRef.current = recording;
            setTutorState(targetState);

            if (autoStop) {
                let sec = AUTO_LISTEN_SECONDS;
                setListenCountdown(sec);
                autoListenTimerRef.current = setInterval(() => {
                    sec -= 1;
                    setListenCountdown(sec);
                    if (sec <= 0) {
                        clearInterval(autoListenTimerRef.current);
                        autoListenTimerRef.current = null;
                        stopRecordingAndSend(targetState === 'recording_answer' ? 'answer_check' : 'doubt');
                    }
                }, 1000);
            }
        } catch (e) {
            setTutorState('idle');
            Alert.alert('Mic Error', 'Could not start recording. You can type your doubt below.');
            setShowTextInput(true);
        }
    };

    const stopRecordingAndSend = async (interactionType = 'doubt') => {
        if (autoListenTimerRef.current) {
            clearInterval(autoListenTimerRef.current);
            autoListenTimerRef.current = null;
        }
        setListenCountdown(0);

        if (!recordingRef.current) return;
        setTutorState('thinking');

        let uri = null;
        try {
            await recordingRef.current.stopAndUnloadAsync();
            uri = recordingRef.current.getURI();
            recordingRef.current = null;
        } catch (e) {
            setTutorState('idle');
            return;
        }

        await processInteraction(interactionType, uri, '');
    };

    const sendTextInteraction = async () => {
        const msg = textFallback.trim();
        if (!msg) return;
        setTextFallback('');
        setShowTextInput(false);
        await pauseTeachingForInterrupt();
        setTutorState('thinking');
        const type = currentTopic?.recall_question ? 'answer_check' : 'doubt';
        await processInteraction(type, null, msg);
    };

    const processInteraction = async (interactionType, audioUri, text) => {
        try {
            const res = await sendTutorInteraction({
                userId: activeUser?.user_id || 0,
                chapterId: chapter.chapter_id,
                topicIndex: currentTopic?.topic_index ?? 0,
                language: tutorLang,
                interactionType,
                audioUri,
                text,
                studentName: activeUser?.name || 'Student',
            });

            if (res?.status === 'limit_reached') {
                setRemainingTurns(0);
                setTutorState('idle');
                Alert.alert('Daily Limit', res.message);
                return;
            }

            if (res?.status !== 'success' || !res?.data) {
                throw new Error(res?.message || 'Interaction failed');
            }

            const d = res.data;
            setLiveTranscript(d.student_transcript || '');
            setLiveReply(d.reply_text || '');
            if (typeof d.remaining_turns === 'number') {
                setRemainingTurns(d.remaining_turns);
            }

            // Play response audio (pre-cached praise for ₹0 OR custom Gemini TTS reply)
            await Audio.setAudioModeAsync({
                allowsRecordingIOS: false,
                playsInSilentModeIOS: true,
            });

            let replySoundUri = null;
            if (d.use_praise_audio && praiseAudioPath) {
                replySoundUri = praiseAudioPath.startsWith('http')
                    ? praiseAudioPath
                    : `${BASE_URL}/${praiseAudioPath}`;
            } else if (d.reply_audio_base64) {
                const ext = d.audio_mime === 'audio/mpeg' ? 'mp3' : 'wav';
                const tempPath = `${FileSystem.cacheDirectory}veeru_reply_${Date.now()}.${ext}`;
                await FileSystem.writeAsStringAsync(tempPath, d.reply_audio_base64, {
                    encoding: FileSystem.EncodingType.Base64,
                });
                replySoundUri = tempPath;
            }

            if (replySoundUri) {
                const { sound } = await Audio.Sound.createAsync(
                    { uri: replySoundUri },
                    { shouldPlay: true }
                );
                soundRef.current = sound;
                setTutorState('playing_reply');

                sound.setOnPlaybackStatusUpdate((status) => {
                    if (status.isLoaded && status.didJustFinish) {
                        if (d.concept_mastered && currentIdx < topics.length - 1) {
                            const nextIdx = currentIdx + 1;
                            setCurrentIdx(nextIdx);
                            playTopicAudio(topics, nextIdx);
                        } else {
                            setTutorState('paused');
                        }
                    }
                });
            } else {
                setTutorState('paused');
            }
        } catch (err) {
            setTutorState('paused');
            Alert.alert('Veeru Tutor', err?.message || 'Could not process voice. Please try again.');
        }
    };

    const handleNextTopic = () => {
        if (currentIdx < topics.length - 1) {
            const nextIdx = currentIdx + 1;
            pausedPositionRef.current = 0;
            setCurrentIdx(nextIdx);
            playTopicAudio(topics, nextIdx);
        }
    };

    const handlePrevTopic = () => {
        if (currentIdx > 0) {
            const prevIdx = currentIdx - 1;
            pausedPositionRef.current = 0;
            setCurrentIdx(prevIdx);
            playTopicAudio(topics, prevIdx);
        }
    };

    const handleTogglePlayPause = async () => {
        if (tutorState === 'playing') {
            await pauseTeachingForInterrupt();
            setTutorState('paused');
        } else if (tutorState === 'paused' && soundRef.current) {
            try {
                await soundRef.current.playAsync();
                setTutorState('playing');
            } catch (e) {
                playTopicAudio(topics, currentIdx, pausedPositionRef.current);
            }
        } else {
            playTopicAudio(topics, currentIdx, 0);
        }
    };

    const bgColors = isDarkMode ? ['#0f172a', '#1e1b4b'] : ['#eff6ff', '#f5f3ff'];

    return (
        <SafeAreaView style={[styles.container, { backgroundColor: theme.background }]}>
            <LinearGradient colors={bgColors} style={styles.container}>
                {/* Header */}
                <View style={styles.header}>
                    <TouchableOpacity onPress={() => navigation.goBack()} style={styles.backBtn}>
                        <Ionicons name="arrow-back" size={24} color={theme.text} />
                    </TouchableOpacity>
                    <View style={{ flex: 1, marginLeft: 10 }}>
                        <Text style={[styles.headerTitle, { color: theme.text }]} numberOfLines={1}>
                            🎙️ Veeru AI Tutor
                        </Text>
                        <Text style={[styles.headerSub, { color: theme.textSecondary }]} numberOfLines={1}>
                            {chapter?.chapter_name || 'Chapter'}
                        </Text>
                    </View>
                    <View style={styles.turnsBadge}>
                        <Text style={styles.turnsText}>⚡ {remainingTurns} left</Text>
                    </View>
                </View>

                {/* Mode & Language Controls */}
                <View style={styles.controlsRow}>
                    <View style={styles.modeToggle}>
                        {['FULL', 'SHORT_RECALL'].map((m) => (
                            <TouchableOpacity
                                key={m}
                                onPress={() => setMode(m)}
                                style={[
                                    styles.modePill,
                                    mode === m && { backgroundColor: '#4f46e5' },
                                ]}
                            >
                                <Text style={[styles.modePillText, { color: mode === m ? '#fff' : theme.textSecondary }]}>
                                    {m === 'FULL' ? 'Full Journey' : 'Short Recall'}
                                </Text>
                            </TouchableOpacity>
                        ))}
                    </View>
                    <View style={styles.langRow}>
                        {LANG_OPTIONS.map((l) => (
                            <TouchableOpacity
                                key={l.code}
                                onPress={() => setTutorLang(l.code)}
                                style={[
                                    styles.langChip,
                                    tutorLang === l.code && { backgroundColor: '#10b981', borderColor: '#10b981' },
                                ]}
                            >
                                <Text style={[styles.langText, { color: tutorLang === l.code ? '#fff' : theme.textSecondary }]}>
                                    {l.label}
                                </Text>
                            </TouchableOpacity>
                        ))}
                    </View>
                </View>

                {/* Main Content */}
                {loading ? (
                    <View style={styles.centerBox}>
                        <ActivityIndicator size="large" color="#4f46e5" />
                        <Text style={[styles.loadingText, { color: theme.text }]}>
                            Preparing Veeru's voice lesson...
                        </Text>
                        <Text style={[styles.loadingSub, { color: theme.textSecondary }]}>
                            First time setup for this chapter takes ~15 seconds. Future plays are instant!
                        </Text>
                    </View>
                ) : errorMsg ? (
                    <View style={styles.centerBox}>
                        <Ionicons name="alert-circle-outline" size={48} color="#ef4444" />
                        <Text style={[styles.loadingText, { color: theme.text, marginTop: 12 }]}>{errorMsg}</Text>
                        <TouchableOpacity onPress={loadSession} style={styles.retryBtn}>
                            <Text style={{ color: '#fff', fontWeight: '700' }}>Try Again</Text>
                        </TouchableOpacity>
                    </View>
                ) : (
                    <>
                        {/* Progress Bar */}
                        <View style={styles.progressBarWrap}>
                            <Text style={[styles.progressLabel, { color: theme.textSecondary }]}>
                                Topic {currentIdx + 1} of {topics.length}
                            </Text>
                            <View style={styles.progressTrack}>
                                <View
                                    style={[
                                        styles.progressFill,
                                        { width: `${((currentIdx + 1) / Math.max(1, topics.length)) * 100}%` },
                                    ]}
                                />
                            </View>
                        </View>

                        {/* Visual Chalkboard */}
                        <ScrollView style={styles.chalkboardScroll} contentContainerStyle={{ paddingBottom: 20 }}>
                            <View style={[styles.chalkboard, { backgroundColor: isDarkMode ? '#1e293b' : '#ffffff' }]}>
                                <View style={styles.avatarRow}>
                                    <Animated.View style={[styles.avatarCircle, { transform: [{ scale: pulseAnim }] }]}>
                                        <Ionicons
                                            name={tutorState.startsWith('recording') ? 'mic' : 'school'}
                                            size={26}
                                            color="#fff"
                                        />
                                    </Animated.View>
                                    <View style={{ flex: 1, marginLeft: 12 }}>
                                        <Text style={[styles.topicTitle, { color: theme.text }]}>
                                            {currentTopic?.title}
                                        </Text>
                                        <Text style={{ fontSize: 12, color: '#4f46e5', fontWeight: '600' }}>
                                            {tutorState === 'playing' && '🔊 Veeru is teaching...'}
                                            {tutorState === 'paused' && '⏸️ Paused — tap Resume or Ask a Doubt'}
                                            {tutorState === 'recording_doubt' && '🎙️ Listening to your doubt... Tap Stop'}
                                            {tutorState === 'recording_answer' && `🎙️ Answer the question! (${listenCountdown}s)`}
                                            {tutorState === 'thinking' && '🤔 Veeru is thinking...'}
                                            {tutorState === 'playing_reply' && '💬 Veeru is replying...'}
                                            {tutorState === 'idle' && '✅ Ready'}
                                        </Text>
                                    </View>
                                </View>

                                {/* Key Exam Terms */}
                                {currentTopic?.key_terms?.length > 0 && (
                                    <View style={styles.termsWrap}>
                                        {currentTopic.key_terms.map((term, idx) => (
                                            <View key={idx} style={styles.termPill}>
                                                <Text style={styles.termText}>{term}</Text>
                                            </View>
                                        ))}
                                    </View>
                                )}

                                {/* Script / Visual Text */}
                                <Text style={[styles.scriptText, { color: theme.text }]}>
                                    {currentTopic?.script_text}
                                </Text>

                                {/* Active Recall Question Box */}
                                {currentTopic?.recall_question ? (
                                    <View style={styles.questionBox}>
                                        <Text style={styles.questionLabel}>💡 Active Recall Question:</Text>
                                        <Text style={[styles.questionText, { color: theme.text }]}>
                                            {currentTopic.recall_question}
                                        </Text>
                                    </View>
                                ) : null}

                                {/* Live Reply Bubble */}
                                {liveReply ? (
                                    <View style={styles.replyBox}>
                                        {liveTranscript ? (
                                            <Text style={styles.transcriptText}>You: "{liveTranscript}"</Text>
                                        ) : null}
                                        <Text style={[styles.replyText, { color: theme.text }]}>
                                            Veeru: {liveReply}
                                        </Text>
                                    </View>
                                ) : null}
                            </View>
                        </ScrollView>

                        {/* Optional Text Fallback */}
                        {showTextInput && (
                            <View style={[styles.textInputRow, { backgroundColor: theme.card }]}>
                                <TextInput
                                    value={textFallback}
                                    onChangeText={setTextFallback}
                                    placeholder="Type your doubt or answer..."
                                    placeholderTextColor={theme.textSecondary}
                                    style={[styles.textInput, { color: theme.text }]}
                                />
                                <TouchableOpacity onPress={sendTextInteraction} style={styles.sendTextBtn}>
                                    <Ionicons name="send" size={18} color="#fff" />
                                </TouchableOpacity>
                            </View>
                        )}

                        {/* Bottom Voice Control Dock */}
                        <View style={[styles.dock, { backgroundColor: isDarkMode ? '#0f172a' : '#ffffff' }]}>
                            <TouchableOpacity
                                onPress={handlePrevTopic}
                                disabled={currentIdx === 0}
                                style={[styles.navBtn, currentIdx === 0 && { opacity: 0.35 }]}
                            >
                                <Ionicons name="play-skip-back" size={22} color={theme.text} />
                            </TouchableOpacity>

                            <TouchableOpacity onPress={handleTogglePlayPause} style={styles.playBtn}>
                                <Ionicons
                                    name={tutorState === 'playing' ? 'pause' : 'play'}
                                    size={24}
                                    color="#fff"
                                />
                            </TouchableOpacity>

                            {/* Main Interrupt / Answer Mic Button */}
                            {tutorState.startsWith('recording') ? (
                                <TouchableOpacity
                                    onPress={() =>
                                        stopRecordingAndSend(
                                            tutorState === 'recording_answer' ? 'answer_check' : 'doubt'
                                        )
                                    }
                                    style={[styles.micBtn, { backgroundColor: '#ef4444' }]}
                                >
                                    <Ionicons name="stop" size={24} color="#fff" />
                                    <Text style={styles.micBtnText}>
                                        {tutorState === 'recording_answer'
                                            ? `Send Answer (${listenCountdown}s)`
                                            : 'Stop & Ask'}
                                    </Text>
                                </TouchableOpacity>
                            ) : (
                                <TouchableOpacity
                                    onPress={() => startRecording('recording_doubt', false)}
                                    disabled={tutorState === 'thinking'}
                                    style={[styles.micBtn, tutorState === 'thinking' && { opacity: 0.5 }]}
                                >
                                    <Ionicons name="mic" size={22} color="#fff" />
                                    <Text style={styles.micBtnText}>शंका विचारा / Ask</Text>
                                </TouchableOpacity>
                            )}

                            <TouchableOpacity
                                onPress={() => setShowTextInput((v) => !v)}
                                style={styles.navBtn}
                            >
                                <Ionicons name="chatbubble-ellipses-outline" size={22} color={theme.text} />
                            </TouchableOpacity>

                            <TouchableOpacity
                                onPress={handleNextTopic}
                                disabled={currentIdx >= topics.length - 1}
                                style={[styles.navBtn, currentIdx >= topics.length - 1 && { opacity: 0.35 }]}
                            >
                                <Ionicons name="play-skip-forward" size={22} color={theme.text} />
                            </TouchableOpacity>
                        </View>
                    </>
                )}
            </LinearGradient>
        </SafeAreaView>
    );
};

const styles = StyleSheet.create({
    container: { flex: 1 },
    header: {
        flexDirection: 'row',
        alignItems: 'center',
        paddingHorizontal: 16,
        paddingVertical: 10,
    },
    backBtn: { padding: 6 },
    headerTitle: { fontSize: 18, fontWeight: '800' },
    headerSub: { fontSize: 12 },
    turnsBadge: {
        backgroundColor: '#fef3c7',
        paddingHorizontal: 10,
        paddingVertical: 4,
        borderRadius: 12,
    },
    turnsText: { color: '#b45309', fontSize: 11, fontWeight: '700' },
    controlsRow: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        paddingHorizontal: 16,
        marginBottom: 8,
    },
    modeToggle: { flexDirection: 'row', backgroundColor: 'rgba(148,163,184,0.18)', borderRadius: 20, padding: 3 },
    modePill: { paddingHorizontal: 10, paddingVertical: 5, borderRadius: 16 },
    modePillText: { fontSize: 11, fontWeight: '700' },
    langRow: { flexDirection: 'row', gap: 6 },
    langChip: {
        paddingHorizontal: 8,
        paddingVertical: 4,
        borderRadius: 12,
        borderWidth: 1,
        borderColor: 'rgba(148,163,184,0.4)',
    },
    langText: { fontSize: 11, fontWeight: '700' },
    progressBarWrap: { paddingHorizontal: 16, marginBottom: 8 },
    progressLabel: { fontSize: 11, fontWeight: '600', marginBottom: 4 },
    progressTrack: { height: 6, backgroundColor: 'rgba(148,163,184,0.25)', borderRadius: 3, overflow: 'hidden' },
    progressFill: { height: '100%', backgroundColor: '#4f46e5', borderRadius: 3 },
    centerBox: { flex: 1, justifyContent: 'center', alignItems: 'center', padding: 24 },
    loadingText: { fontSize: 16, fontWeight: '700', marginTop: 14, textAlign: 'center' },
    loadingSub: { fontSize: 13, marginTop: 6, textAlign: 'center' },
    retryBtn: { marginTop: 16, backgroundColor: '#4f46e5', paddingHorizontal: 20, paddingVertical: 10, borderRadius: 20 },
    chalkboardScroll: { flex: 1, paddingHorizontal: 16 },
    chalkboard: {
        borderRadius: 18,
        padding: 16,
        elevation: 3,
        shadowColor: '#000',
        shadowOpacity: 0.08,
        shadowRadius: 8,
    },
    avatarRow: { flexDirection: 'row', alignItems: 'center', marginBottom: 12 },
    avatarCircle: {
        width: 50,
        height: 50,
        borderRadius: 25,
        backgroundColor: '#4f46e5',
        justifyContent: 'center',
        alignItems: 'center',
    },
    topicTitle: { fontSize: 17, fontWeight: '800' },
    termsWrap: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginBottom: 12 },
    termPill: {
        backgroundColor: 'rgba(79, 70, 229, 0.12)',
        paddingHorizontal: 10,
        paddingVertical: 4,
        borderRadius: 10,
    },
    termText: { color: '#4f46e5', fontSize: 12, fontWeight: '700' },
    scriptText: { fontSize: 15, lineHeight: 23 },
    questionBox: {
        marginTop: 14,
        padding: 12,
        borderRadius: 12,
        backgroundColor: 'rgba(245, 158, 11, 0.12)',
        borderLeftWidth: 4,
        borderLeftColor: '#f59e0b',
    },
    questionLabel: { fontSize: 12, fontWeight: '800', color: '#d97706', marginBottom: 4 },
    questionText: { fontSize: 14, fontWeight: '600', lineHeight: 20 },
    replyBox: {
        marginTop: 14,
        padding: 12,
        borderRadius: 12,
        backgroundColor: 'rgba(16, 185, 129, 0.12)',
        borderLeftWidth: 4,
        borderLeftColor: '#10b981',
    },
    transcriptText: { fontSize: 12, fontStyle: 'italic', color: '#059669', marginBottom: 4 },
    replyText: { fontSize: 14, fontWeight: '600', lineHeight: 20 },
    textInputRow: {
        flexDirection: 'row',
        alignItems: 'center',
        paddingHorizontal: 12,
        paddingVertical: 8,
        borderTopWidth: 1,
        borderTopColor: 'rgba(148,163,184,0.2)',
    },
    textInput: { flex: 1, fontSize: 14, paddingVertical: 6 },
    sendTextBtn: { backgroundColor: '#4f46e5', padding: 10, borderRadius: 20, marginLeft: 8 },
    dock: {
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'space-between',
        paddingHorizontal: 14,
        paddingVertical: 12,
        borderTopWidth: 1,
        borderTopColor: 'rgba(148,163,184,0.2)',
    },
    navBtn: { padding: 8 },
    playBtn: {
        width: 44,
        height: 44,
        borderRadius: 22,
        backgroundColor: '#10b981',
        justifyContent: 'center',
        alignItems: 'center',
    },
    micBtn: {
        flexDirection: 'row',
        alignItems: 'center',
        backgroundColor: '#4f46e5',
        paddingHorizontal: 16,
        paddingVertical: 10,
        borderRadius: 24,
        gap: 6,
    },
    micBtnText: { color: '#fff', fontWeight: '800', fontSize: 13 },
});

export default VeeruTutorScreen;
